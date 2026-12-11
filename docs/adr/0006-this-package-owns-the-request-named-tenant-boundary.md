# ADR-0006 — This package owns the request-named tenant boundary

Status: accepted direction, implementation pending atomic-unit review and landing (2026-12-11).

The host/path/sole boundary belongs to the generic tenancy substrate, as the flagship’s ADR-0162 directs. This changes the homes and config name of Tower ADR-0010’s mechanics, not its request identity, membership or URL decisions. Federation, synchronization and isolated-database write policy remain in Tower.

`TenantTopology`, `TenantAdmission`, identification/central-domain delegates, membership and suspension live here. `Route::beamTenantBoundary` encloses routes without declaring one. Hosts pass authentication, policy, base and membership selection explicitly. Tower’s intentional `towerTenantBoundary` composition entry delegates here and adds its write policy; it is not a compatibility alias.

Topology is deploy-only `beam.tenancy.topology`, configured by `BEAM_TENANCY_TOPOLOGY`. Exactly one host/path/sole value is required. There is no old FQCN alias or old Tower config fallback. Root’s 2026-12-11 09:19 ruling requires producers, measured active hosts/starters and their pins to land atomically. No caller is selected from an authenticated seat or ambient session.

Coded refusal strings retain their existing wire values even where their historical prefix says tower. The package’s coded vocabulary owns them now. The standalone enclosure orders stancl identification and central-domain policy even when automatic host route-file loading is disabled.

References: splicewire/tower `docs/adr/0010-a-request-names-its-tenant-by-host-by-path-or-as-the-sole-tenant-never-by-seat.md`; splicewire/splicewire-app ADR-0162; ecosystem mcp-tenant-boundary-lift research 01/02 and root’s atomic migration ruling.
