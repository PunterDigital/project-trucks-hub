<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyRemoval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** "Let back in" on the company's edit page (#7475): owners and managers. */
class CompanyRemovalController extends Controller
{
    public function destroy(Request $request, Company $company, CompanyRemoval $removal): RedirectResponse
    {
        abort_unless($company->roleOf($request->user())?->canManage() ?? false, 403);
        abort_unless($removal->company_id === $company->id, 404);

        $name = $removal->user->name;
        $removal->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name can join again.', ['name' => $name])]);

        return to_route('companies.edit', $company);
    }
}
