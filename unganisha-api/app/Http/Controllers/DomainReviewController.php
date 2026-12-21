<?php

namespace App\Http\Controllers;

use App\Models\DomainReview;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

/**
 * Manual content/compliance review queue — any registered domain, whether
 * or not we host it, needs a human to periodically confirm it isn't being
 * used for something illegal (porn, scams, ...): as registrar we can carry
 * liability for that regardless of where it's hosted. Tasks are generated
 * by domains:generate-reviews (~every 10 days per domain). Flagging one
 * never takes action by itself — it opens a ticket for another staff member
 * to decide what to do, same caution as the automated site-health alerts.
 */
class DomainReviewController extends Controller
{
    public function index(Request $request)
    {
        $query = DomainReview::with(['domain:id,name,client_id', 'domain.client:id,name', 'reviewer:id,name', 'ticket:id,ticket_number,status']);

        $query->where('status', $request->get('status', 'pending'));

        if ($request->filled('due_date')) {
            // Drilling into one day from the Schedule tab.
            $query->whereDate('due_date', $request->get('due_date'));
        } elseif ($request->get('status', 'pending') === 'pending' && $request->get('due') !== 'all') {
            // Default view: today's actual workload (due or overdue), not the
            // whole month's backlog — staff need a daily number to work
            // through, not 250 items dumped on them at once.
            $query->where('due_date', '<=', now()->toDateString());
        }

        $page = $query->orderBy('due_date')->paginate($request->get('per_page', 30));

        $page->getCollection()->transform(fn (DomainReview $r) => [
            'id'          => $r->id,
            'domain'      => $r->domain?->name,
            'client'      => $r->domain?->client ? ['id' => $r->domain->client->id, 'name' => $r->domain->client->name] : null,
            'due_date'    => $r->due_date?->toDateString(),
            'days_overdue' => ($r->status === 'pending' && $r->due_date->isPast())
                ? now()->startOfDay()->diffInDays($r->due_date->copy()->startOfDay())
                : 0,
            'status'      => $r->status,
            'reviewed_by' => $r->reviewer?->name,
            'reviewed_at' => $r->reviewed_at?->toISOString(),
            'notes'       => $r->notes,
            'ticket'      => $r->ticket ? ['id' => $r->ticket->id, 'ticket_number' => $r->ticket->ticket_number, 'status' => $r->ticket->status] : null,
        ]);

        return response()->json(['data' => $page]);
    }

    public function stats()
    {
        return response()->json([
            'pending'   => DomainReview::where('status', 'pending')->count(),
            'due_today' => DomainReview::where('status', 'pending')->whereDate('due_date', now()->toDateString())->count(),
            'overdue'   => DomainReview::where('status', 'pending')->where('due_date', '<', now()->startOfDay())->count(),
            'flagged'   => DomainReview::where('status', 'flagged')->count(),
        ]);
    }

    /**
     * Day-by-day plan for the rest of the current calendar month: how many
     * reviews are due each remaining day, so staff see a sustainable daily
     * quota instead of just a total. Resets itself every month — once the
     * 1st arrives, domains:generate-reviews spreads new first-time tasks
     * across the new month's days again (see GenerateDomainReviews).
     */
    public function schedule()
    {
        $today = now()->startOfDay();
        $monthEnd = now()->endOfMonth()->startOfDay();

        $counts = DomainReview::where('status', 'pending')
            ->whereBetween('due_date', [$today->toDateString(), $monthEnd->toDateString()])
            ->selectRaw('due_date, COUNT(*) as count')
            ->groupBy('due_date')
            ->get()
            ->keyBy(fn ($r) => $r->due_date->toDateString());

        $overdue = DomainReview::where('status', 'pending')->where('due_date', '<', $today->toDateString())->count();

        $days = [];
        $cursor = $today->copy();
        while ($cursor->lte($monthEnd)) {
            $date = $cursor->toDateString();
            $days[] = [
                'date'             => $date,
                'label'            => $cursor->isToday() ? 'Today' : $cursor->format('D, j M'),
                'is_today'         => $cursor->isToday(),
                'count'            => (int) ($counts[$date]->count ?? 0) + ($cursor->isToday() ? $overdue : 0),
                'overdue_included' => $cursor->isToday() ? $overdue : 0,
            ];
            $cursor->addDay();
        }

        return response()->json([
            'month'                    => $today->format('F Y'),
            'days_remaining'           => $today->diffInDays($monthEnd) + 1,
            'total_pending_this_month' => array_sum(array_column($days, 'count')),
            'days'                     => $days,
        ]);
    }

    /** Site checked, nothing wrong with its content. */
    public function markOk(Request $request, DomainReview $domainReview)
    {
        $data = $request->validate(['notes' => 'nullable|string|max:2000']);

        $domainReview->update([
            'status'      => 'ok',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'notes'       => $data['notes'] ?? null,
        ]);

        return response()->json(['data' => $domainReview->fresh()]);
    }

    /** Site checked, content looks like a violation — opens a ticket for another staff member to decide on, never acts alone. */
    public function flag(Request $request, DomainReview $domainReview)
    {
        $data = $request->validate(['notes' => 'required|string|max:2000']);

        $domainReview->load('domain');
        $domain = $domainReview->domain;

        $ticket = Ticket::createNumbered([
            'tenant_id'       => $domainReview->tenant_id,
            'client_id'       => $domain?->client_id,
            'subject'         => "Possible content violation: {$domain?->name}",
            'department'      => 'support',
            'related_service' => $domain?->name,
            'status'          => 'open',
            'priority'        => 'high',
        ]);
        $ticket->replies()->create([
            'tenant_id'   => $domainReview->tenant_id,
            'author_type' => 'staff',
            'user_id'     => $request->user()->id,
            'message'     => "Flagged during a manual content review: {$data['notes']}",
        ]);

        $domainReview->update([
            'status'      => 'flagged',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'notes'       => $data['notes'],
            'ticket_id'   => $ticket->id,
        ]);

        $staff = User::withPermission($domainReview->tenant_id, 'site_health.manage')
            ->where('id', '!=', $request->user()->id);
        if ($staff->isNotEmpty()) {
            Notification::send($staff, new \App\Notifications\DomainReviewFlaggedNotification($domain?->name ?? 'a domain', $ticket));
        }

        return response()->json(['data' => $domainReview->fresh(['ticket'])]);
    }
}
