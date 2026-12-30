<?php

namespace App\Services\ControlPlane;

use App\Models\Publisher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PublisherSearch
{
    public static function term(Request $request): string
    {
        $value = $request->input('q');

        return is_string($value) ? mb_substr(trim($value), 0, 255) : '';
    }

    public static function pattern(string $term): string
    {
        return '%'.strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    /** Staff only. Keep organization, publisher, user and site soft-delete scopes intact. */
    public static function query(string $term, bool $includeSites): Builder
    {
        $query = Publisher::query()->has('organization');
        if ($term === '') {
            return $query;
        }

        $like = self::pattern($term);
        $query->where(function (Builder $match) use ($term, $like, $includeSites): void {
            $match->whereRaw("LOWER(display_name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(legal_name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(business_domain) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(billing_email) LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('organization', fn (Builder $org) => $org->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('organization.users', fn (Builder $users) => $users->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('contacts', fn (Builder $contacts) => $contacts
                    ->whereColumn('publisher_contacts.organization_id', 'publishers.organization_id')
                    ->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]));

            if (Str::isUlid($term)) {
                $match->orWhereRaw('LOWER(publishers.id) = ?', [strtolower($term)]);
            }

            if ($includeSites && ! str_contains($term, '@')) {
                $match->orWhereHas('sites', fn (Builder $sites) => $sites
                    ->whereColumn('sites.organization_id', 'publishers.organization_id')
                    ->where(fn (Builder $site) => $site->whereRaw("LOWER(primary_domain) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereHas('domains', fn (Builder $domains) => $domains
                            ->whereColumn('site_domains.organization_id', 'sites.organization_id')
                            ->whereRaw("LOWER(domain) LIKE ? ESCAPE '!'", [$like]))));
            }
        });

        if (str_contains($term, '@')) {
            $email = mb_strtolower($term);
            $query->orderByRaw('CASE WHEN LOWER(publishers.billing_email) = ?
                OR EXISTS (SELECT 1 FROM users WHERE users.organization_id = publishers.organization_id
                    AND users.deleted_at IS NULL AND LOWER(users.email) = ?)
                OR EXISTS (SELECT 1 FROM publisher_contacts c WHERE c.publisher_id = publishers.id
                    AND c.organization_id = publishers.organization_id AND LOWER(c.email) = ?)
                THEN 0 ELSE 1 END', [$email, $email, $email]);
        }

        return $query;
    }
}
