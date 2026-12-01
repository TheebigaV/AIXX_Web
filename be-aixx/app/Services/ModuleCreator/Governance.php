<?php

namespace App\Services\ModuleCreator;

/**
 * Permissions and roles for AI-assisted curriculum development. Every stage of the
 * question workflow needs its own permission, and each approval stage must be signed
 * off by a different person (two independent SMEs, then the ECS).
 */
final class Governance
{
    public const AI_GENERATE = 'ai-generate';         // run the Module Creator
    public const AI_MANAGE = 'ai-manage';             // providers, credentials, budgets, usage
    public const REVIEW_SME = 'curriculum-review-sme'; // SME level 1 and level 2 reviews
    public const REVIEW_ECS = 'curriculum-review-ecs'; // EduTech Curriculum Specialist approval
    public const PUBLISH = 'curriculum-publish';       // content release (publish / archive)

    public const PERMISSIONS = [self::AI_GENERATE, self::AI_MANAGE, self::REVIEW_SME, self::REVIEW_ECS, self::PUBLISH];

    public const ROLES = [
        'Curriculum Developer' => [self::AI_GENERATE],
        'SME Reviewer' => [self::REVIEW_SME],
        'EduTech Curriculum Specialist' => [self::REVIEW_ECS],
        'Content Release Admin' => [self::PUBLISH],
        'AI Administrator' => [self::AI_MANAGE, self::AI_GENERATE],
    ];

    /** Review stages in order, with the permission each one needs. */
    public const STAGES = [
        'sme1' => self::REVIEW_SME,
        'sme2' => self::REVIEW_SME,
        'ecs' => self::REVIEW_ECS,
        'release' => self::PUBLISH,
    ];

    /**
     * Permission check that does not depend on the request's auth guard: admin API calls run
     * under the 'sanctum' guard while permissions may be stored under 'web' (or vice versa).
     */
    public static function allows(\App\Models\User $user, string $permission): bool
    {
        foreach (array_keys(config('auth.guards', [])) as $guard) {
            try {
                if ($user->hasPermissionTo($permission, $guard)) {
                    return true;
                }
            } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist|\Spatie\Permission\Exceptions\GuardDoesNotMatch) {
                // not defined for this guard
            }
        }

        return false;
    }

    public const STAGE_LABELS = [
        'sme1' => 'SME review (level 1)',
        'sme2' => 'SME review (level 2)',
        'ecs' => 'EduTech Curriculum Specialist review',
        'release' => 'Ready for release',
    ];
}
