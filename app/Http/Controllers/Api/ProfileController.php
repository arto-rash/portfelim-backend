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

        $nameChanged = $user->isDirty('name');
        $user->save();

        // The public link is made from the name; it follows the new one and
        // the old link keeps redirecting.
        if ($nameChanged) {
            $user->teacherProfile?->syncSlugToName($user);
        }

        return response()->json($request->user()->fresh());
    }
}
