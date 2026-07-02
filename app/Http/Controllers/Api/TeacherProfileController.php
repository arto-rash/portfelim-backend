<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TeacherProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * A teacher managing their own public profile (routes under role:teacher).
 */
class TeacherProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->profileFor($request)->load(['certificates', 'experiences']));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'headline' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:5000'],
            'subjects' => ['nullable', 'array', 'max:20'],
            'subjects.*' => ['string', 'max:100'],
            'location' => ['nullable', 'string', 'max:255'],
            'is_public' => ['sometimes', 'boolean'],
        ]);

        $profile = $this->profileFor($request);
        $profile->fill($data);

        // Refuse publishing an effectively empty profile.
        if ($profile->is_public && blank($profile->headline) && blank($profile->bio)) {
            throw ValidationException::withMessages([
                'is_public' => [trans('profile.publish_empty')],
            ]);
        }

        $profile->save();

        return response()->json($profile->load(['certificates', 'experiences']));
    }

    public function storeAvatar(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $profile = $this->profileFor($request);

        if ($profile->avatar_path) {
            Storage::disk('local')->delete($profile->avatar_path);
        }

        $profile->avatar_path = $request->file('file')->store('profiles/'.$request->user()->id, 'local');
        $profile->save();

        return response()->json($profile);
    }

    public function destroyAvatar(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        if ($profile->avatar_path) {
            Storage::disk('local')->delete($profile->avatar_path);
            $profile->avatar_path = null;
            $profile->save();
        }

        return response()->json($profile);
    }

    public function storeCv(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);

        $profile = $this->profileFor($request);

        if ($profile->cv_path) {
            Storage::disk('local')->delete($profile->cv_path);
        }

        $file = $request->file('file');
        $profile->cv_path = $file->store('profiles/'.$request->user()->id, 'local');
        $profile->cv_original_name = $file->getClientOriginalName();
        $profile->save();

        return response()->json($profile);
    }

    public function destroyCv(Request $request): JsonResponse
    {
        $profile = $this->profileFor($request);

        if ($profile->cv_path) {
            Storage::disk('local')->delete($profile->cv_path);
            $profile->cv_path = null;
            $profile->cv_original_name = null;
            $profile->save();
        }

        return response()->json($profile);
    }

    public function storeCertificate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'issuer' => ['nullable', 'string', 'max:255'],
            'issued_on' => ['nullable', 'date'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $profile = $this->profileFor($request);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $data['file_path'] = $file->store('profiles/'.$request->user()->id, 'local');
            $data['original_name'] = $file->getClientOriginalName();
        }
        unset($data['file']);

        $certificate = $profile->certificates()->create($data);

        return response()->json($certificate, 201);
    }

    public function destroyCertificate(Request $request, int $id): JsonResponse
    {
        $certificate = $this->profileFor($request)->certificates()->findOrFail($id);

        if ($certificate->file_path) {
            Storage::disk('local')->delete($certificate->file_path);
        }
        $certificate->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    public function storeExperience(Request $request): JsonResponse
    {
        $experience = $this->profileFor($request)
            ->experiences()
            ->create($this->validateExperience($request));

        return response()->json($experience, 201);
    }

    public function updateExperience(Request $request, int $id): JsonResponse
    {
        $experience = $this->profileFor($request)->experiences()->findOrFail($id);
        $experience->update($this->validateExperience($request));

        return response()->json($experience);
    }

    public function destroyExperience(Request $request, int $id): JsonResponse
    {
        $this->profileFor($request)->experiences()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validateExperience(Request $request): array
    {
        $data = $request->validate([
            'workplace' => ['required', 'string', 'max:255'],
            'position' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_current' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        // A current position has no end date.
        if (! empty($data['is_current'])) {
            $data['end_date'] = null;
        }

        return $data;
    }

    /** The teacher's profile, created (with a slug) on first access. */
    private function profileFor(Request $request): TeacherProfile
    {
        $user = $request->user();

        return TeacherProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['slug' => TeacherProfile::generateSlug($user)],
        );
    }
}
