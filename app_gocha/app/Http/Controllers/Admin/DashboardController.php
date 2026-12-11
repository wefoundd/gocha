<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminNav;
use App\Admin\AdminPermission;
use App\Models\BusinessListing;
use App\Models\ContentReport;
use App\Models\User;
use App\Models\VerificationSubmission;
use App\Support\BusinessListingStatus;
use App\Support\VerificationStatus;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends AdminController
{
    public function index(Request $request): View
    {
        $admin = $this->admin($request);

        // A count is computed only for a role that may open the page behind it.
        $counts = [];

        if ($admin->allows(AdminPermission::REPORTS_VIEW)) {
            $counts['Open reports'] = ContentReport::query()->where('status', ContentReport::STATUS_OPEN)->count();
        }

        if ($admin->allows(AdminPermission::USERS_VIEW)) {
            $counts['Users'] = User::query()->count();
            $counts['New users, 7 days'] = User::query()->where('created_at', '>=', now()->subDays(7))->count();
        }

        if ($admin->allows(AdminPermission::BUSINESSES_VIEW)) {
            $counts['Businesses waiting for review'] = BusinessListing::query()
                ->where('status', BusinessListingStatus::PENDING_REVIEW)->count();
        }

        if ($admin->allows(AdminPermission::VERIFICATIONS_VIEW)) {
            $counts['Verifications waiting'] = VerificationSubmission::query()
                ->where('status', VerificationStatus::PENDING)->count();
        }

        return view('admin.dashboard', [
            'counts' => $counts,
            'pages' => AdminNav::for($admin),
        ]);
    }
}
