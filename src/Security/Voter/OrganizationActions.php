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
    case Edit = 'organization_edit';
    #[NotSensitive]
    case ViewAuditLog = 'organization_view_audit_log';
    // Groundwork for org deletion (not yet implemented).
    case SoftDelete = 'organization_soft_delete';
    case Restore = 'organization_restore';

    // Team & member management — owner-only.
    #[NotSensitive]
    case ViewTeams = 'organization_view_teams';
    case CreateTeam = 'organization_create_team';
    case RenameTeam = 'organization_rename_team';
    case DeleteTeam = 'organization_delete_team';
    case AddTeamMember = 'organization_add_team_member';
    case RemoveTeamMember = 'organization_remove_team_member';

    #[NotSensitive]
    case ViewMembers = 'organization_view_members';
    case RemoveMember = 'organization_remove_member';

    // Invitations, owner-only. Accepting and declining are invitee actions, see AccountActions.
    #[NotSensitive]
    case ViewInvitations = 'organization_view_invitations';
    case InviteMember = 'organization_invite_member';
    case ResendInvitation = 'organization_resend_invitation';
    case RevokeInvitation = 'organization_revoke_invitation';

    #[NotSensitive]
    case View = 'organization_view';

    // Any org member may leave on their own.
    case Leave = 'organization_leave';
}
