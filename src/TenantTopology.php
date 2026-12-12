<?php

namespace Splicewire\Beam\Tenancy;

use InvalidArgumentException;
use Splicewire\Beam\Tenancy\Http\Middleware\InitializeTenancyBySoleTenant;
use Splicewire\Beam\Tenancy\Http\Middleware\EnsureTenantNotSuspended;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;
use Stancl\Tenancy\Resolvers\PathTenantResolver;

/**
 * The one tenancy-topology contract Tower ships (tower-is-splicewire D4′; ADR-0010): how a request names its tenant.
 *
 * Each mode composes an EXISTING identification middleware. `host` uses stancl's subdomain initializer, `path` uses
 * stancl's path initializer, and `sole` uses beam-tenancy's sole-tenant initializer. There is no parallel tenancy
 * engine here. Every mode then runs the same tenant request policy (suspension, the write block), and after the host's
 * authentication, the same membership check. No mode derives the tenant from the authenticated seat or the session:
 * authentication proves the principal, and {@see ResolveTenantUser} authorizes it against the tenant the request named.
 */
enum TenantTopology: string
{
    case Host = 'host';
    case Path = 'path';
    case Sole = 'sole';

    /** The path segment a `path` topology puts before every base: `w/{tenant}`. */
    public const PATH_PREFIX = 'w';

    /**
     * The configured topology, or a refusal. An unknown word, a non-string (a list of modes), a combination such as
     * `host,path` and an empty value all refuse: one install has exactly one way of naming its tenant.
     */
    public static function configured(): self
    {
        $value = config('beam.tenancy.topology');

        $topology = is_string($value) ? self::tryFrom($value) : null;

        if ($topology === null) {
            throw new InvalidArgumentException(sprintf(
                'beam.tenancy.topology must be exactly one of [%s]; got %s. One install names its tenant one way. Rebuild the config cache after renaming TOWER_TENANCY_TOPOLOGY to BEAM_TENANCY_TOPOLOGY.',
                implode(', ', array_column(self::cases(), 'value')),
                is_string($value) ? "'{$value}'" : get_debug_type($value),
            ));
        }

        return $topology;
    }

    /** The shell's default tenant-state gate: suspension (403). A host adds its own write block / further policy via $policy. */
    public const DEFAULT_POLICY = [EnsureTenantNotSuspended::class];

    /**
     * The middleware a tenant route group declares, in array order: the group, identification, the tenant-state policy, the
     * central-domain guard (host only), the host's authentication, then membership.
     *
     * Laravel then applies middleware priority: the central-domain guard runs before identification.
     * This declaration array is not the resolved execution order.
     *
     * With the defaults, `host` is the flagship's tenant `api/v1` stack exactly. A group with another documented
     * shape keeps it: a guest-token group without the write block, a public group with no authentication and no
     * membership, a machine-principal group with authentication but no membership. Only identification and the
     * central-domain guard come from the topology. `path` and `sole` serve tenant routes on the central host, so they
     * carry no central-domain guard: it would refuse every one of their requests.
     *
     * @param  list<string>  $authenticate
     * @param  list<string>  $policy
     * @param  list<string>  $authorizeMiddleware  the host's membership/authorization middleware (e.g. Tower's ResolveTenantUser); empty for a group without membership
     * @return list<string>
     */
    public function middleware(
        array $authenticate,
        string $group = 'api',
        array $policy = self::DEFAULT_POLICY,
        array $authorizeMiddleware = [],
    ): array {
        return [
            $group,
            $this->identification(),
            ...$policy,
            ...($this === self::Host ? [PreventAccessFromCentralDomains::class] : []),
            ...$authenticate,
            ...$authorizeMiddleware,
        ];
    }

    /**
     * The first URL segments this topology claims from the host's catch-alls: `w` in `path`, nothing otherwise.
     *
     * @return list<string>
     */
    public function reservedPrefixes(): array
    {
        return $this === self::Path ? [self::PATH_PREFIX] : [];
    }

    /** The identification middleware this topology composes. */
    public function identification(): string
    {
        return match ($this) {
            self::Host => InitializeTenancyBySubdomain::class,
            self::Path => InitializeTenancyByPath::class,
            self::Sole => InitializeTenancyBySoleTenant::class,
        };
    }

    /**
     * The route prefix for a tenant surface mounted at `$base`. `path` puts the tenant at or BEFORE the base
     * (`w/{tenant}/api/v1`), so a client keeps one base URL and never rewrites an operation path. `{tenant}` is the
     * route's FIRST parameter, which stancl's path initializer requires.
     */
    public function prefix(string $base): string
    {
        $base = trim($base, '/');

        if ($this !== self::Path) {
            return $base;
        }

        return trim(self::PATH_PREFIX.'/{'.PathTenantResolver::$tenantParameterName.'}/'.$base, '/');
    }

    /** The concrete URL base for one tenant: `/w/acme/api/v1` in `path`, the base unchanged otherwise. */
    public function baseFor(string $base, string $tenantKey): string
    {
        if ($this !== self::Path) {
            return $base;
        }

        return '/'.self::PATH_PREFIX.'/'.rawurlencode($tenantKey).'/'.ltrim($base, '/');
    }
}
