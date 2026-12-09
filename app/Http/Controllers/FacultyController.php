<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Faculty;
use App\Models\LeaveRequest;
use App\Notifications\LeaveStatusNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FacultyController extends Controller
{
    /**
     * Get faculty listing, details, workloads, and leave requests scoped by role.
     */
    public function index()
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            $faculty = Faculty::with(['user', 'timetables.batch.course'])->get();
            $leaves = LeaveRequest::with('faculty.user')->get();
        } elseif ($user->role === 'faculty') {
            $faculty = Faculty::with(['user', 'timetables.batch.course'])
                ->where('user_id', $user->id)
                ->get();
            $ownFacultyIds = $faculty->pluck('id')->all();
            $leaves = empty($ownFacultyIds)
                ? collect()
                : LeaveRequest::with('faculty.user')->whereIn('faculty_id', $ownFacultyIds)->get();
        } else {
            abort(403, 'Forbidden: Insufficient permissions.');
        }

        $workload = [];
        foreach ($faculty as $teacher) {
            $totalMinutes = 0;
            foreach ($teacher->timetables as $slot) {
                $start = strtotime($slot->start_time);
                $end = strtotime($slot->end_time);
                $totalMinutes += ($end - $start) / 60;
            }
            $totalHours = round($totalMinutes / 60, 2);

            $workload[] = [
                'faculty_id' => $teacher->id,
                'name' => $teacher->user->name,
                'department' => $teacher->department,
                'current_hours' => $totalHours,
                'max_hours' => $teacher->max_teaching_hours,
                'status' => $totalHours > $teacher->max_teaching_hours
                    ? 'Overloaded'
                    : ($totalHours == $teacher->max_teaching_hours ? 'Optimal' : 'Underutilized'),
            ];
        }

        return response()->json([
            'faculty' => $faculty,
            'workload' => $workload,
            'leaves' => $leaves,
        ]);
    }

    /**
     * Create leave request (Faculty for themselves, or Admin).
     */
    public function storeLeave(Request $request)
    {
        $user = auth()->user();

        $request->validate([
            'faculty_id' => 'nullable|exists:faculty,id',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'required|string|max:500',
        ]);

        if ($user->role === 'faculty') {
            $ownFaculty = Faculty::where('user_id', $user->id)->firstOrFail();

            if ($request->filled('faculty_id') && (int) $request->faculty_id !== (int) $ownFaculty->id) {
                abort(403, 'Forbidden: Cannot submit leave for another faculty member.');
            }

            $targetFacultyId = $ownFaculty->id;
        } elseif ($user->role === 'admin') {
            $request->validate([
                'faculty_id' => 'required|exists:faculty,id',
            ]);
            $targetFacultyId = (int) $request->faculty_id;
        } else {
            abort(403, 'Forbidden: Insufficient permissions.');
        }

        $leave = LeaveRequest::create([
            'faculty_id' => $targetFacultyId,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'reason' => $request->reason,
            'status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Leave request submitted successfully.',
            'leave' => $leave,
        ]);
    }

    /**
     * Approve or reject a leave request (Admin only).
     */
    public function updateLeaveStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:approved,rejected',
        ]);

        $leave = LeaveRequest::with('faculty.user')->findOrFail($id);
        $oldStatus = $leave->status;

        $leave->update([
            'status' => $request->status,
        ]);

        try {
            $leave->faculty->user->notify(new LeaveStatusNotification(
                $leave->faculty->user->name,
                $leave->start_date,
                $leave->end_date,
                $leave->status,
                $leave->reason
            ));
        } catch (\Exception $e) {
            Log::error('Failed to notify leave request: ' . $e->getMessage());
        }

        try {
            AuditLog::create([
                'user_id' => auth()->id(),
                'action' => 'leave_status_changed',
                'auditable_type' => LeaveRequest::class,
                'auditable_id' => $leave->id,
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $leave->status],
                'ip_address' => $request->ip(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log leave status audit: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Leave request has been ' . strtoupper($request->status) . '.',
            'leave' => $leave,
        ]);
    }
}
