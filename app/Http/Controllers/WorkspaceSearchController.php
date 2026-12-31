<?php

namespace App\Http\Controllers;

use App\Enums\OrganizationType;
use App\Models\Publisher;
use App\Models\Site;
use App\Services\ControlPlane\PublisherSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Records for the command palette (Ctrl+K). Pages come from the sidebar in the
 * browser; this endpoint only adds publishers and websites the signed-in user
 * may already open. Organization scoping comes from the models' global scope,
 * so a publisher only ever finds its own websites.
 */
final class WorkspaceSearchController extends Controller
{
    private const LIMIT = 6;

    public function __invoke(Request $request): JsonResponse
    {
        $query = PublisherSearch::term($request);
        if (mb_strlen($query) < 2) {
            return response()->json(['results' => []]);
        }

        $user = $request->user();
        $staff = $user->organization?->type === OrganizationType::HorusMedia;
        $like = PublisherSearch::pattern($query);
        $results = [];

        if ($staff && $user->hasPermission('publishers.view')) {
            // Broad terms already return website rows. Also find their owners for domain-like queries.
            PublisherSearch::query($query, str_contains($query, '.') && $user->hasPermission('sites.view'))
                ->orderBy('display_name')
                ->limit(self::LIMIT)
                ->get(['id', 'display_name', 'legal_name', 'status'])
                ->each(function (Publisher $publisher) use (&$results): void {
                    $results[] = [
                        'group' => 'Publishers',
                        'label' => $publisher->display_name ?: $publisher->legal_name,
                        'hint' => $publisher->legal_name !== $publisher->display_name ? (string) $publisher->legal_name : '',
                        'url' => route('admin.publishers.show', $publisher),
                        'icon' => 'users',
                    ];
                });
        }

        if ($user->hasPermission('sites.view')) {
            Site::query()
                ->where(fn ($builder) => $builder->whereRaw("LOWER(display_name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(primary_domain) LIKE ? ESCAPE '!'", [$like]))
                ->orderBy('primary_domain')
                ->limit(self::LIMIT)
                ->get(['id', 'display_name', 'primary_domain'])
                ->each(function (Site $site) use (&$results, $staff): void {
                    $results[] = [
                        'group' => __('Websites'),
                        'label' => (string) $site->primary_domain,
                        'hint' => $site->display_name !== $site->primary_domain ? (string) $site->display_name : '',
                        'url' => $staff ? route('admin.sites.show', $site) : route('publisher.sites.show', $site),
                        'icon' => 'globe',
                    ];
                });
        }

        return response()->json(['results' => $results]);
    }
}
