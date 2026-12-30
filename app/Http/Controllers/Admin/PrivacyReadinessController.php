<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ConfigEnvironment;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Privacy\PrivacyReadinessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PrivacyReadinessController extends Controller
{
    /** Old bookmarks and stale forms must never mint a link for the retired Loader flow. */
    public function run(Site $site): never
    {
        abort(410, 'The Loader privacy diagnostic has been retired. Review consent settings and CMP evidence in Site 360.');
    }

    public function googleCmp(Request $request, Site $site, PrivacyReadinessService $privacy): RedirectResponse
    {
        $data = $request->validate([
            'environment' => ['required', Rule::enum(ConfigEnvironment::class)],
            'cmp_name' => ['required', 'string', 'max:255'],
            'tcf_cmp_id' => ['required', 'integer', 'between:0,4294967295'],
            'platform' => ['required', Rule::in(['WEB', 'APP', 'CTV', 'WEB_AND_APP', 'WEB_APP_CTV'])],
            'last_verification_date' => ['required', 'date', 'before_or_equal:today'],
            'operator_verification_status' => ['required', Rule::in(['VERIFIED', 'NOT_VERIFIED'])],
        ]);
        $privacy->recordGoogleCmpEvidence($site, ConfigEnvironment::from($data['environment']), $data, $request->user());

        return back()->with('status', 'Google CMP operator evidence recorded. This does not certify legal compliance.');
    }
}
