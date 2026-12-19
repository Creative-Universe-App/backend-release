<?php

namespace App\Services\Support;

use App\Services\Portal\CreativeRoleGroups;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LoginTicketAccess
{
    public function canReview(array $current): bool
    {
        return $current['state'] === 'completed' && in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true);
    }

    public function reviewableTickets(array $current): Builder
    {
        abort_unless($this->canReview($current), 403);
        $query = DB::table('support_login_tickets');
        if ($current['role'] !== 'admin') {
            $query->where('assignee_id', $current['user']->id);
        }

        return $query;
    }
}
