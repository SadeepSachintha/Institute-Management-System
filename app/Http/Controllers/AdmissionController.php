<?php

namespace App\Http\Controllers;

use App\Models\Fee;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdmissionController extends Controller
{
    /**
     * Get students profile details scoped by role and ownership.
     */
    public function index()
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            return response()->json(Student::with('user')->get());
        }

        if ($user->role === 'faculty') {
            $students = Student::with('user')->get()->makeHidden(['medical_records']);

            return response()->json($students);
        }

        if ($user->role === 'student') {
            return response()->json(
                Student::with('user')->where('user_id', $user->id)->get()
            );
        }

        if ($user->role === 'parent') {
            return response()->json(
                Student::with('user')
                    ->whereHas('parents', fn ($q) => $q->where('user_id', $user->id))
                    ->get()
            );
        }

        abort(403, 'Forbidden: Insufficient permissions.');
    }

    /**
     * Onboard a new student inquiry / applicant (Admin only).
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'status' => 'required|string|in:inquiry,applicant,enrolled',
            'academic_history' => 'nullable|string',
            'demographic_data' => 'nullable|string',
            'fee_id' => 'nullable|exists:fees,id',
        ]);

        return DB::transaction(function () use ($request) {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make(Str::random(32)),
                'role' => 'student',
            ]);

            $year = date('Y');
            $random = random_int(1000, 9999);
            $studentId = "TEMP-{$year}-{$random}";

            $student = Student::create([
                'user_id' => $user->id,
                'student_id' => $studentId,
                'status' => $request->status,
                'academic_history' => $request->academic_history,
                'demographic_data' => $request->demographic_data,
            ]);

            if ($request->status === 'applicant' && $request->fee_id) {
                $fee = Fee::find($request->fee_id);
                Invoice::create([
                    'student_id' => $student->id,
                    'fee_id' => $fee->id,
                    'amount' => $fee->amount,
                    'discount' => 0.00,
                    'status' => 'unpaid',
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Student onboarded successfully.',
                'student' => $student->load('user'),
            ]);
        });
    }

    /**
     * Upload verification documents for a student to private storage.
     */
    public function uploadDocument(Request $request, $id)
    {
        $request->validate([
            'document' => 'required|file|mimes:pdf,jpg,png|max:2048',
        ]);

        $student = Student::findOrFail($id);
        $user = auth()->user();

        if ($user->role === 'student' && (int) $student->user_id !== (int) $user->id) {
            abort(403, 'Forbidden: You may only upload documents for your own profile.');
        }

        if (!in_array($user->role, ['admin', 'student'], true)) {
            abort(403, 'Forbidden: Insufficient permissions.');
        }

        if ($request->hasFile('document')) {
            $path = $request->file('document')->store('documents', 'local');
            $student->update([
                'document_path' => $path,
                'document_status' => 'pending',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Verification document uploaded successfully.',
                'path' => $path,
            ]);
        }

        return response()->json(['error' => 'No file uploaded'], 400);
    }

    /**
     * Serve student verification document securely (Admin or owning Student).
     */
    public function downloadDocument(Request $request, $id)
    {
        $student = Student::findOrFail($id);
        $user = auth()->user();

        if ($user->role === 'student' && (int) $student->user_id !== (int) $user->id) {
            abort(403, 'Forbidden: You may only access your own verification document.');
        }

        if (!in_array($user->role, ['admin', 'student'], true)) {
            abort(403, 'Forbidden: Insufficient permissions.');
        }

        if (empty($student->document_path)) {
            abort(404, 'No verification document found.');
        }

        $normalized = ltrim(str_replace('\\', '/', $student->document_path), '/');
        if (str_contains($normalized, '..')) {
            abort(403, 'Invalid document path.');
        }

        if (Storage::disk('local')->exists($normalized)) {
            return Storage::disk('local')->response($normalized, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if (Storage::disk('public')->exists($normalized)) {
            return Storage::disk('public')->response($normalized, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort(404, 'Verification document file not found.');
    }

    /**
     * Verify or reject student documents (Admin only).
     */
    public function verifyDocument(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|in:approved,rejected',
        ]);

        $student = Student::findOrFail($id);
        $updateData = [
            'document_status' => $request->status,
        ];

        if ($request->status === 'approved') {
            $updateData['status'] = 'enrolled';
        }

        $student->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Document status updated to ' . $request->status . ' successfully.',
            'student' => $student->load('user'),
        ]);
    }
}
