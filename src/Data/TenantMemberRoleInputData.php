<?php

namespace Splicewire\Beam\Tenancy\Data;

use Illuminate\Validation\Rule;
use Schemastud\DataSchemas\Attributes\Description;
use Spatie\LaravelData\Support\Validation\ValidationContext;
use Splicewire\Beam\Accounts\Roles\RoleDefinitionRegistry;
use Splicewire\Beam\Data\BeamData;

/**
 * The change-a-member's-role body (api-surface-coherence ticket 64).
 *
 * The vocabulary comes from the same registry the `roles` read endpoint publishes, so a host role
 * appears in both surfaces together.
 */
class TenantMemberRoleInputData extends BeamData
{
    public function __construct(
        #[Description('The role to move the member to. Must be one of the values the member-roles endpoint lists as assignable, ownership transfer included.')]
        public string $role,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            'role' => ['required', Rule::in(app(RoleDefinitionRegistry::class)->assignableValues())],
        ];
    }
}
