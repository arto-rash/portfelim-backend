<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SpeechToText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Voice input: a teacher's short recording back as text for the box. */
class TranscribeController extends Controller
{
    public function store(Request $request, SpeechToText $stt): JsonResponse
    {
        $request->validate([
            // 16 kHz mono 16-bit WAV is 32 KB a second: 6 MB is about three minutes.
            'audio' => ['required', 'file', 'max:6144'],
            'live' => ['sometimes', 'boolean'],
        ]);

        $wav = (string) file_get_contents($request->file('audio')->getRealPath());
        if (! str_starts_with($wav, 'RIFF') || substr($wav, 8, 4) !== 'WAVE') {
            return response()->json(['message' => __('Recording could not be read.')], 422);
        }

        $text = $stt->transcribe($wav, $request->boolean('live'));
        if ($text === null) {
            return response()->json(['message' => __('Voice input is not available right now. Please type instead.')], 503);
        }

        return response()->json(['text' => $text]);
    }
}
