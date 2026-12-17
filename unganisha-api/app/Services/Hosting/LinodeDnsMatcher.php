<?php

namespace App\Services\Hosting;

use App\Models\Domain;
use App\Models\LinodeResource;

class LinodeDnsMatcher
{
    /**
     * Domains whose live DNS no longer resolves to their OWN cPanel
     * server's IP — the only thing that actually proves traffic isn't
     * hitting cPanel anymore. A Linode instance's label/client_id is NOT a
     * safe proxy for "our own shared infra, always ignore": confirmed live
     * that "MoinfoTechMasterServer"/"MoinfoTechSlaveServer" (no client_id)
     * are ordinary Linode boxes on Linode's own network, unrelated to the
     * real WHM server (a different host entirely, e.g. ice.superdnssite.com
     * on SingleHop) — they were already directly serving OTHER clients'
     * sites outside any resold-VPS billing record. So any domain whose zone
     * apex IP differs from its own cPanel server's resolved IP is flagged,
     * regardless of which Linode instance (or none) it matches.
     *
     * Excludes domains still on Moinfotech's own shared nsset (NS-MOINFO /
     * NS-MOINFO2): their real NS delegation is our own DNS, not Linode's, so
     * a Linode-side zone's A records (if one even exists) are never queried
     * by a real visitor and prove nothing either way — confirmed live for
     * robinashop.co.tz, which has such a stale pre-created zone.
     *
     * Keyed by each HostingAccount's own id, not its domain name — several
     * domains have more than one cPanel account (e.g. a "System" web
     * hosting package plus a separate email-only package for the same
     * domain), and only the website-serving one can ever be legitimately
     * flagged; keying by domain name would leak that flag onto the other,
     * unrelated account for the same domain too (confirmed live for
     * plmstore.co.tz / catego.co.tz).
     *
     * @param  \Illuminate\Support\Collection<int,\App\Models\HostingAccount>  $accounts  must have `server` loaded
     * @return \Illuminate\Support\Collection<string,array<string>> keyed by HostingAccount id, value = the zone's apex IPs
     */
    public function flaggedDomains($accounts)
    {
        $domainNames = $accounts->pluck('domain')->filter()->unique()->values();
        $lowerNames = $domainNames->map(fn ($n) => strtolower($n));

        $nssetByLowerName = Domain::whereIn('name', $domainNames)->get(['name', 'nsset_handle'])
            ->mapWithKeys(fn ($d) => [strtolower($d->name) => $d->nsset_handle]);

        $apexIpsByLowerName = LinodeResource::where('type', 'domain')
            ->whereIn('label', $lowerNames)
            ->get(['label', 'meta'])
            ->mapWithKeys(fn ($r) => [$r->label => ($r->meta ?? [])['dns']['apex_ips'] ?? []])
            ->filter(fn ($ips) => !empty($ips));

        // Resolve each unique WHM server's own IP once (not stored on the
        // Server row — only its hostname is), so dozens of accounts on the
        // same server don't trigger a DNS lookup each.
        $serverIpById = $accounts->pluck('server')->filter()->unique('id')
            ->mapWithKeys(function ($server) {
                $resolved = $server->hostname ? gethostbyname($server->hostname) : false;
                return [$server->id => ($resolved && $resolved !== $server->hostname) ? $resolved : null];
            });

        // Label an IP with its Linode instance name when it is one, so the
        // UI can say "points to IkumiTech" instead of a bare IP — purely
        // cosmetic, falls back to the IP itself for anything else.
        $labelByIp = LinodeResource::where('type', 'instance')->get(['label', 'ipv4'])
            ->flatMap(fn ($r) => collect($r->ipv4 ?? [])->mapWithKeys(fn ($ip) => [$ip => $r->label]));

        $flagged = collect();
        foreach ($accounts as $account) {
            $label = strtolower($account->domain);
            if (str_starts_with((string) $nssetByLowerName->get($label), 'NS-MOINFO')) {
                continue;
            }

            // An email-only cPanel package (e.g. a client's real website
            // runs on Linode via a separate Web Hosting subscription, while
            // this cPanel account only provides their mailboxes) never owns
            // the domain's apex A record — mail is routed by MX, not the
            // apex IP — so comparing apex IPs proves nothing for these and
            // always "flags" them. Confirmed live for sephilsapphire.co.tz.
            if (str_contains(strtolower((string) $account->package), 'e-mail')) {
                continue;
            }

            $apexIps = $apexIpsByLowerName->get($label);
            $serverIp = $account->server_id ? $serverIpById->get($account->server_id) : null;
            // Need both sides to compare — an unresolved server IP or a
            // missing/empty zone proves nothing, so don't flag on a guess.
            if (!$apexIps || !$serverIp) {
                continue;
            }

            if (!in_array($serverIp, $apexIps, true)) {
                $flagged->put($account->id, collect($apexIps)->map(fn ($ip) => $labelByIp->get($ip, $ip))->values()->all());
            }
        }

        return $flagged;
    }

    /**
     * Same apex-IP-vs-server-IP check as {@see flaggedDomains()}, but for a
     * single domain before any HostingAccount exists yet — used to skip
     * provisioning a brand new cPanel account for a domain whose DNS
     * already lives on Linode (shared infra or a dedicated VPS), rather
     * than detecting it only after the fact. Confirmed live this matters
     * for leruma.co.tz / mainstore.co.tz, whose "Web Plus Hosting"
     * subscription would otherwise provision a cPanel account nobody uses.
     *
     * @return array<string>|null  the zone's apex IPs (Linode instance
     *   labels where resolvable) if DNS points away from $server, else null
     */
    public function domainPointsAwayFromServer(string $domain, \App\Models\Server $server): ?array
    {
        $label = strtolower($domain);

        $nsset = Domain::where('name', $domain)->value('nsset_handle');
        if (str_starts_with((string) $nsset, 'NS-MOINFO')) {
            return null;
        }

        $apexIps = LinodeResource::where('type', 'domain')->where('label', $label)->value('meta');
        $apexIps = ($apexIps ?? [])['dns']['apex_ips'] ?? [];
        if (empty($apexIps)) {
            return null;
        }

        $resolved = $server->hostname ? gethostbyname($server->hostname) : false;
        $serverIp = ($resolved && $resolved !== $server->hostname) ? $resolved : null;
        if (!$serverIp || in_array($serverIp, $apexIps, true)) {
            return null;
        }

        $labelByIp = LinodeResource::where('type', 'instance')->get(['label', 'ipv4'])
            ->flatMap(fn ($r) => collect($r->ipv4 ?? [])->mapWithKeys(fn ($ip) => [$ip => $r->label]));

        return collect($apexIps)->map(fn ($ip) => $labelByIp->get($ip, $ip))->values()->all();
    }
}
