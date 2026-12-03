<?php

namespace App\Http\Controllers\Api\Mobile\Organisation;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\Tenant;
use Illuminate\Http\Request;

/** Base for HR endpoints: the signed-in learner must be an HR manager of an organisation; data is limited to it. */
abstract class OrgController extends Controller
{
    protected function hr(Request $request): Student
    {
        /** @var Student $student */
        $student = $request->user();
        abort_unless($student->isHrManager(), response()->json([
            'success' => false, 'code' => 'not_hr_manager', 'message' => 'Only HR managers of an organisation can do this.',
        ], 403));

        return $student;
    }

    protected function tenant(Request $request): Tenant
    {
        return $this->hr($request)->tenant;
    }
}
