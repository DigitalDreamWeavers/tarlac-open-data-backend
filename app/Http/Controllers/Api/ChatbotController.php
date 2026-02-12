<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use App\Models\Contribute;

class ChatbotController extends Controller
{
    /**
     * Handle chat messages using Google Gemini 1.5 Flash
     */
    public function chat(Request $request)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
            'history' => 'array|nullable',
        ]);

        $userMessage = $request->input('message');
        $history = $request->input('history', []);

        // 1. Get System Context (Cached for performance)
        $context = Cache::remember('chatbot_context', 300, function () { // Cache for 5 minutes
            return $this->buildSystemContext();
        });

        // 2. Prepare Payload for Gemini
        $payload = [
            'contents' => $this->formatHistory($history, $userMessage),
            'systemInstruction' => [
                'parts' => [
                    ['text' => $context]
                ]
            ],
            'generationConfig' => [
                'temperature' => 0.7,
                'maxOutputTokens' => 800, // Keep responses concise
            ]
        ];

        // 3. Call Gemini API
        $apiKey = env('GEMINI_API_KEY');
        if (!$apiKey) {
            return response()->json(['error' => 'Chatbot is not configured properly (Missing GEMINI_API_KEY).'], 503);
        }

        $response = Http::retry(3, 1000)->withHeaders(['Content-Type' => 'application/json'])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/gemini-flash-latest:generateContent?key={$apiKey}", $payload);

        if ($response->failed()) {
            \Log::error('Gemini API Error:', $response->json());
            return response()->json(['error' => 'Failed to get response from AI.'], 500);
        }

        $data = $response->json();
        $aiResponse = $data['candidates'][0]['content']['parts'][0]['text'] ?? "I'm sorry, I couldn't process that.";

        return response()->json(['response' => $aiResponse]);
    }

    /**
     * Build the system prompt with context about available data
     */
    private function buildSystemContext()
    {
        $datasets = Contribute::where('status', 'approved')
            ->with(['categories', 'tags'])
            ->latest()
            ->take(50) // Limit context size
            ->get();

        $summary = "You are the AI Assistant for the Tarlac Open Data Portal. Your goal is to help users find datasets and map layers available on the platform.\n\n";
        $summary .= "Available Data Resources:\n";

        foreach ($datasets as $data) {
            $type = $data->request_type === 'map_layer' ? 'Map Layer' : 'Dataset';
            $cats = $data->categories->pluck('name')->implode(', ');
            $tags = $data->tags->pluck('name')->implode(', ');
            
            $summary .= "- [{$type}] {$data->title}: {$data->message}. (Category: {$cats}, Tags: {$tags})\n";
        }

        $summary .= "\nInstructions:\n";
        $summary .= "1. Answer questions based ONLY on the available data above.\n";
        $summary .= "2. If a user asks for data not listed, suggest checking the 'Datasets' or 'Map Layers' page or contacting Tarlac Planning Office.\n";
        $summary .= "3. Be helpful, concise, and professional.\n";
        $summary .= "4. Provide links to pages if relevant (e.g., /datasets or /map).\n";

        return $summary;
    }

    /**
     * Format message history for Gemini API
     */
    private function formatHistory($history, $newMessage)
    {
        $contents = [];

        // Add history
        foreach ($history as $msg) {
            $role = ($msg['role'] === 'user') ? 'user' : 'model';
            $contents[] = [
                'role' => $role,
                'parts' => [['text' => $msg['content']]]
            ];
        }

        // Add current message
        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $newMessage]]
        ];

        return $contents;
    }
}
