<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobPost;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public qurum page (/q/{slug}) — the institution's face on the platform:
 * about, open jobs, and its teachers who have published profiles.
 * No auth; slugs are subdomain-ready for later (bdu.portfelim.com).
 */
class PublicOrgController extends Controller
{
    public function show(string $slug): JsonResponse
    {
        $org = Organization::where('slug', $slug)->firstOrFail();

        $jobs = $org->jobPosts()
            ->where('status', JobPost::STATUS_OPEN)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest()
            ->get()
            ->map(fn (JobPost $post) => [
                'id' => $post->id,
                'title' => $post->title,
                'subject' => $post->subject,
                'location' => $post->location,
                'employment_type' => $post->employment_type,
                'salary' => $post->salary,
                'created_at' => $post->created_at->toIso8601String(),
            ]);

        $teachers = $org->activeMembers()
            ->where('users.role', User::ROLE_TEACHER)
            ->with('teacherProfile')
            ->get()
            ->filter(fn (User $member) => $member->teacherProfile?->is_public)
            ->values()
            ->map(fn (User $member) => [
                'slug' => $member->teacherProfile->slug,
                'name' => $member->name,
                'headline' => $member->teacherProfile->headline,
                'subjects' => $member->teacherProfile->subjects ?? [],
                'has_avatar' => (bool) $member->teacherProfile->avatar_path,
                'is_premium' => $member->teacherProfile->isPremium(),
            ]);

        return response()->json([
            'name' => $org->name,
            'slug' => $org->slug,
            'about' => $org->about,
            'location' => $org->location,
            'website' => $org->website,
            'has_logo' => (bool) $org->logo_path,
            'members_count' => $org->activeMembers()->count(),
            'jobs' => $jobs,
            'teachers' => $teachers,
        ]);
    }

    public function logo(string $slug): StreamedResponse
    {
        $org = Organization::where('slug', $slug)->firstOrFail();

        abort_unless($org->logo_path && Storage::disk('local')->exists($org->logo_path), 404);

        return Storage::disk('local')->response($org->logo_path);
    }
}
