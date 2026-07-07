<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'school' => ['nullable', 'string', 'max:255'],
            'organization' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'current_password' => ['required_with:password', 'current_password'],
        ]);

        $user = $request->user();
        $user->name = $data['name'];
        if ($user->isStaff()) {
            $user->organization = $data['organization'] ?? $user->organization;
        } else {
            $user->school = $data['school'] ?? null;
        }

        if (! empty($data['password'])) {
            // The model casts 'password' as 'hashed', so assigning the plain
            // value hashes it on save.
            $user->password = $data['password'];
        }

        $user->save();

        return response()->json($request->user()->fresh());
    }
}
