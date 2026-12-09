<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AnalyticsController extends Controller
{
    protected function analyticsClient()
    {
        $baseUrl = rtrim((string) config('services.analytics.base_url', 'http://127.0.0.1:8080'), '/');
        $apiKey = config('services.analytics.api_key');

        $headers = [];
        if (is_string($apiKey) && $apiKey !== '') {
            $headers['X-Internal-API-Key'] = $apiKey;
        }

        return [$baseUrl, $headers];
    }

    /**
     * Fetch predictive risk assessment for a specific student.
     */
    public function getStudentRisk($studentId)
    {
        if (!ctype_digit((string) $studentId) || (int) $studentId <= 0) {
            return response()->json([
                'error' => true,
                'message' => 'Invalid student identifier.',
            ], 400);
        }

        [$baseUrl, $headers] = $this->analyticsClient();

        try {
            $response = Http::withHeaders($headers)
                ->timeout(5)
                ->get("{$baseUrl}/predict-risk/" . (int) $studentId);

            if ($response->successful()) {
                return response()->json($response->json());
            }

            Log::warning('Analytics predict-risk returned non-2xx status', ['status' => $response->status()]);

            return response()->json([
                'error' => true,
                'message' => 'Analytics service returned an error response.',
            ], 500);
        } catch (\Exception $e) {
            Log::error('Analytics predict-risk connection error: ' . $e->getMessage());

            return response()->json([
                'error' => true,
                'message' => 'Unable to connect to predictive analytics microservice.',
            ], 500);
        }
    }

    /**
     * Fetch enrollment forecast indices.
     */
    public function getEnrollmentForecast()
    {
        [$baseUrl, $headers] = $this->analyticsClient();

        try {
            $response = Http::withHeaders($headers)
                ->timeout(5)
                ->get("{$baseUrl}/forecast-enrollment");

            if ($response->successful()) {
                return response()->json($response->json());
            }

            Log::warning('Analytics forecast-enrollment returned non-2xx status', ['status' => $response->status()]);

            return response()->json([
                'error' => true,
                'message' => 'Analytics service returned an error response.',
            ], 500);
        } catch (\Exception $e) {
            Log::error('Analytics forecast-enrollment connection error: ' . $e->getMessage());

            return response()->json([
                'error' => true,
                'message' => 'Unable to connect to predictive analytics microservice.',
            ], 500);
        }
    }

    /**
     * Trigger retraining of the AI Risk model.
     */
    public function retrainModel()
    {
        [$baseUrl, $headers] = $this->analyticsClient();

        try {
            $response = Http::withHeaders($headers)
                ->timeout(30)
                ->post("{$baseUrl}/train");

            if ($response->successful()) {
                return response()->json($response->json());
            }

            Log::warning('Analytics train returned non-2xx status', ['status' => $response->status()]);

            return response()->json([
                'error' => true,
                'message' => 'Analytics service returned an error response.',
            ], 500);
        } catch (\Exception $e) {
            Log::error('Analytics train connection error: ' . $e->getMessage());

            return response()->json([
                'error' => true,
                'message' => 'Unable to connect to predictive analytics microservice.',
            ], 500);
        }
    }
}
