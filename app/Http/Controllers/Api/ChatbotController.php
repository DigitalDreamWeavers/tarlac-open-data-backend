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
     * Handle chat messages using Anthropic Claude 3.5 Sonnet
     */
    public function chat(Request $request)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
            'history' => 'array|nullable',
        ]);

        $userMessage = $request->input('message');
        $history = $request->input('history', []);

        // 1. Get System Context (Cached)
        $context = Cache::remember('chatbot_context', 300, function () {
            return $this->buildSystemContext();
        });

        // 2. Prepare Payload for Anthropic
        $messages = $this->formatHistoryForClaude($history, $userMessage);

        $payload = [
            'model' => 'claude-3-5-sonnet-20240620',
            'max_tokens' => 1024,
            'system' => $context,
            'messages' => $messages,
            'temperature' => 0.7,
        ];

        // 3. Call Anthropic API
        $apiKey = env('ANTHROPIC_API_KEY');
        if (!$apiKey) {
            return response()->json(['error' => 'Chatbot is not configured properly (Missing ANTHROPIC_API_KEY).'], 503);
        }

        $response = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ])->post('https://api.anthropic.com/v1/messages', $payload);

        if ($response->failed()) {
            \Log::error('Claude API Error:', $response->json());
            return response()->json(['error' => 'Failed to get response from AI.'], 500);
        }

        $data = $response->json();
        $aiResponse = $data['content'][0]['text'] ?? "I'm sorry, I couldn't process that.";

        return response()->json(['response' => $aiResponse]);
    }

    /**
     * Build the system prompt
     */
    private function buildSystemContext()
    {
        $datasets = Contribute::where('status', 'approved')
            ->with(['categories', 'tags'])
            ->latest()
            ->take(50)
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
        $summary .= "2. Be helpful, concise, and professional.\n";
        $summary .= "3. Provide links if relevant.\n";

        return $summary;
    }

    /**
     * Format message history for Claude
     */
    private function formatHistoryForClaude($history, $newMessage)
    {
        $messages = [];

        foreach ($history as $msg) {
            // Map 'model' (from Gemini/Frontend) to 'assistant' (Claude)
            $role = ($msg['role'] === 'model' || $msg['role'] === 'assistant') ? 'assistant' : 'user';
            
            $messages[] = [
                'role' => $role,
                'content' => $msg['content']
            ];
        }

        // Add current message
        $messages[] = [
            'role' => 'user',
            'content' => $newMessage
        ];

        return $messages;
    }
}
