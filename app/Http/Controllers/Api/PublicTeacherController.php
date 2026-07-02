<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TeacherProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public teacher directory + profile pages. No auth middleware — but a bearer
 * token, when present, lets an owner preview their unpublished profile.
 */
class PublicTeacherController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = TeacherProfile::query()
            ->where('is_public', true)
            ->join('users', 'users.id', '=', 'teacher_profiles.user_id')
            ->select('teacher_profiles.*', 'users.name');

        if ($q = trim((string) $request->query('q'))) {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw('lower(users.name) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(teacher_profiles.headline, ?)) like ?', ['', $like])
                    ->orWhereRaw('lower(coalesce(teacher_profiles.subjects, ?)) like ?', ['', $like])
                    ->orWhereRaw('lower(coalesce(teacher_profiles.location, ?)) like ?', ['', $like]);
            });
        }

        if ($request->boolean('premium')) {
            $query->where('teacher_profiles.premium_until', '>', now());
        }

        // Premium profiles rank first; ties break by recency.
        $page = $query
            ->orderByRaw('CASE WHEN teacher_profiles.premium_until > ? THEN 0 ELSE 1 END', [now()])
            ->latest('teacher_profiles.updated_at')
            ->paginate(12);

        $page->getCollection()->transform(fn (TeacherProfile $p) => [
            'slug' => $p->slug,
            'name' => $p->name,
            'headline' => $p->headline,
            'subjects' => $p->subjects ?? [],
            'location' => $p->location,
            'has_avatar' => (bool) $p->avatar_path,
            'is_premium' => $p->isPremium(),
        ]);

        return response()->json($page);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $profile = $this->visibleProfile($slug);
        $profile->load(['user:id,name,school', 'certificates', 'experiences']);

        return response()->json([
            'slug' => $profile->slug,
            'name' => $profile->user->name,
            'school' => $profile->user->school,
            'headline' => $profile->headline,
            'bio' => $profile->bio,
            'subjects' => $profile->subjects ?? [],
            'location' => $profile->location,
            'is_public' => $profile->is_public,
            'is_premium' => $profile->isPremium(),
            'has_avatar' => (bool) $profile->avatar_path,
            'has_cv' => (bool) $profile->cv_path,
            'cv_original_name' => $profile->cv_original_name,
            'certificates' => $profile->certificates->map(fn ($c) => [
                'id' => $c->id,
                'title' => $c->title,
                'issuer' => $c->issuer,
                'issued_on' => $c->issued_on?->toDateString(),
                'has_file' => (bool) $c->file_path,
            ]),
            'experiences' => $profile->experiences,
        ]);
    }

    public function avatar(string $slug): StreamedResponse
    {
        // Avatars skip the is_public check: <img> tags can't send a bearer
        // token, so an owner previewing an unpublished profile needs this.
        $profile = TeacherProfile::where('slug', $slug)->firstOrFail();

        abort_unless($profile->avatar_path && Storage::disk('local')->exists($profile->avatar_path), 404);

        return Storage::disk('local')->response($profile->avatar_path);
    }

    public function cv(string $slug): StreamedResponse
    {
        $profile = $this->visibleProfile($slug);

        abort_unless($profile->cv_path && Storage::disk('local')->exists($profile->cv_path), 404);

        return Storage::disk('local')->response($profile->cv_path, $profile->cv_original_name);
    }

    public function certificateFile(string $slug, int $certificate): StreamedResponse
    {
        $profile = $this->visibleProfile($slug);
        $cert = $profile->certificates()->findOrFail($certificate);

        abort_unless($cert->file_path && Storage::disk('local')->exists($cert->file_path), 404);

        return Storage::disk('local')->response($cert->file_path, $cert->original_name);
    }

    /** Profile by slug — 404 unless published or viewed by its owner. */
    private function visibleProfile(string $slug): TeacherProfile
    {
        $profile = TeacherProfile::where('slug', $slug)->firstOrFail();

        abort_unless(
            $profile->is_public || auth('sanctum')->user()?->id === $profile->user_id,
            404,
        );

        return $profile;
    }
}
