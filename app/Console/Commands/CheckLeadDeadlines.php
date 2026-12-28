<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Services\LeadNotifier;
use App\Services\LeadWorkflow;
use Illuminate\Console\Command;

/**
 * Runs every 15 minutes (routes/console.php; the server needs the `schedule:run` cron):
 *  1. a temporary send-back whose hours ran out goes back to the role that sent it;
 *  2. the employee holding a lead past its deadline gets one alert per deadline;
 *  3. Admins get one digest of the leads that newly went overdue.
 */
class CheckLeadDeadlines extends Command
{
    protected $signature = 'leads:check-deadlines';

    protected $description = 'Return expired send-backs and alert on overdue leads';

    public function handle(LeadWorkflow $workflow, LeadNotifier $notifier): int
    {
        $base = Lead::query()
            ->whereNotNull('current_role_id')
            ->whereNull('workflow_completed_at')
            ->whereNotNull('deadline')
            ->where('deadline', '<', now());

        // 1. Expired send-backs.
        $returned = 0;
        (clone $base)->whereNotNull('sent_back_at')->get()->each(function (Lead $lead) use ($workflow, &$returned) {
            if ($workflow->expireSendBack($lead)) {
                $returned++;
            }
        });

        // 2. Overdue alerts, once per deadline (a returned lead has a new deadline, so it is re-read).
        $alerted = collect();
        (clone $base)->with('currentRole')->get()->each(function (Lead $lead) use ($workflow, $notifier, $alerted) {
            if ($lead->overdue_notified_for && $lead->overdue_notified_for->equalTo($lead->deadline)) {
                return;
            }
            $role = $workflow->currentRole($lead);
            if (! $role) {
                return;
            }
            $notifier->overdue($lead, $role, $workflow->assigneeFor($lead, $role)?->user);
            $lead->forceFill(['overdue_notified_for' => $lead->deadline])->saveQuietly();
            $alerted->push($lead);
        });

        // 3. One digest to the Admins.
        $notifier->escalateOverdue($alerted);

        $this->info("Returned {$returned} expired send-back(s); alerted {$alerted->count()} overdue lead(s).");

        return self::SUCCESS;
    }
}
