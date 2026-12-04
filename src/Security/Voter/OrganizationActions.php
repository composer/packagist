<?php declare(strict_types=1);

/*
 * This file is part of Packagist.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *     Nils Adermann <naderman@naderman.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Security\Voter;

use App\Security\AdvancedAccountProtection\NotSensitive;

/**
 * Organization actions guarded by {@see OrganizationVoter}.
 */
enum OrganizationActions: string
{
    case Edit = 'edit';
    #[NotSensitive]
    case ViewAuditLog = 'view-audit-log';
    // Groundwork for org deletion (not yet implemented).
    case SoftDelete = 'soft-delete';
    case Restore = 'restore';

    // Team & member management — owner-only.
    #[NotSensitive]
    case ViewTeams = 'view-teams';
    case CreateTeam = 'create-team';
    case RenameTeam = 'rename-team';
    case DeleteTeam = 'delete-team';
    case AddTeamMember = 'add-team-member';
    case RemoveTeamMember = 'remove-team-member';

    #[NotSensitive]
    case ViewMembers = 'view-members';
    case RemoveMember = 'remove-member';

    // Invitations, owner-only. Accepting and declining are invitee actions, see AccountActions.
    #[NotSensitive]
    case ViewInvitations = 'view-invitations';
    case InviteMember = 'invite-member';
    case ResendInvitation = 'resend-invitation';
    case RevokeInvitation = 'revoke-invitation';

    #[NotSensitive]
    case View = 'view';

    // Any org member may leave on their own.
    case Leave = 'leave';
}
