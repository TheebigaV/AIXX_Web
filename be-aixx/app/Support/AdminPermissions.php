<?php

namespace App\Support;

/**
 * Permissions for admin areas that handle money, identity or enterprise data
 * (tenants, ambassadors and payouts, payments, certificates, ...).
 * Super Admin receives all of them (see the 2026_12_14 migration and SetupPermissionsController).
 * Checked by the `admin.can` route middleware.
 */
final class AdminPermissions
{
    public const STUDENTS = 'admin-students';
    public const TENANTS = 'admin-tenants';
    public const AMBASSADORS = 'admin-ambassadors';
    public const QUESTION_LIBRARY = 'admin-question-library';
    public const CONTRIBUTORS = 'admin-contributors';
    public const CERTIFICATES = 'admin-certificates';
    public const LEARNING_ASSIGNMENTS = 'admin-learning-assignments';
    public const INSTITUTIONS = 'admin-institutions';
    public const PAYMENTS = 'admin-payments';
    public const ANALYTICS = 'admin-analytics';

    /** Checked by App\Policies\ProjectPolicy (admin projects CRUD). */
    public const PROJECTS = ['projects-viewany', 'projects-view', 'projects-create', 'projects-update', 'projects-delete'];

    public const ALL = [
        self::STUDENTS,
        self::TENANTS,
        self::AMBASSADORS,
        self::QUESTION_LIBRARY,
        self::CONTRIBUTORS,
        self::CERTIFICATES,
        self::LEARNING_ASSIGNMENTS,
        self::INSTITUTIONS,
        self::PAYMENTS,
        self::ANALYTICS,
    ];
}
