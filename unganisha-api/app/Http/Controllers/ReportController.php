<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Client;
use App\Models\ClientSubscription;
use App\Models\CommunicationLog;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Followup;
use App\Models\PaymentIn;
use App\Models\PaymentOut;
use App\Models\SatisfactionCall;
use App\Models\Statutory;
use App\Models\SystemVerification;
use App\Models\SystemVerificationReport;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Extract validated start/end dates from request, defaulting to current month.
     */
    private function dateRange(Request $request): array
    {
        $start = $request->input('start_date')
            ? Carbon::parse($request->input('start_date'))->startOfDay()
            : now()->startOfMonth()->startOfDay();

        $end = $request->input('end_date')
            ? Carbon::parse($request->input('end_date'))->endOfDay()
            : now()->endOfMonth()->endOfDay();

        return [$start, $end];
    }

    // ─── 1. Revenue Summary ──────────────────────────────────────

    public function revenueSummary(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        // Monthly invoiced vs collected
        $months = [];
        $cursor = $start->copy()->startOfMonth();
        while ($cursor->lte($end)) {
            $key = $cursor->format('Y-m');
            $monthStart = $cursor->copy()->startOfMonth();
            $monthEnd = $cursor->copy()->endOfMonth();

            $invoiced = Document::where('type', 'invoice')
                ->whereBetween('date', [$monthStart, $monthEnd])
                ->sum('total');

            $collected = PaymentIn::whereBetween('payment_date', [$monthStart, $monthEnd])
                ->sum('amount');

            $months[] = [
                'month' => $cursor->format('M Y'),
                'invoiced' => round((float) $invoiced, 2),
                'collected' => round((float) $collected, 2),
            ];
            $cursor->addMonth();
        }

        $totalInvoiced = collect($months)->sum('invoiced');
        $totalCollected = collect($months)->sum('collected');
        $collectionRate = $totalInvoiced > 0
            ? round(($totalCollected / $totalInvoiced) * 100, 1)
            : 0;

        // Growth: compare with same-length prior period
        $periodDays = $start->diffInDays($end) + 1;
        $priorStart = $start->copy()->subDays($periodDays);
        $priorEnd = $start->copy()->subDay()->endOfDay();

        $priorInvoiced = (float) Document::where('type', 'invoice')
            ->whereBetween('date', [$priorStart, $priorEnd])
            ->sum('total');

        $growth = $priorInvoiced > 0
            ? round((($totalInvoiced - $priorInvoiced) / $priorInvoiced) * 100, 1)
            : null;

        // Supporting data: individual invoices in the period
        $invoices = Document::with('client')
            ->where('type', 'invoice')
            ->whereBetween('date', [$start, $end])
            ->orderByDesc('date')
            ->get()
            ->map(function ($doc) {
                $paid = $doc->payments()->sum('amount');
                return [
                    'id' => $doc->id,
                    'document_number' => $doc->document_number,
                    'client_name' => $doc->client?->name,
                    'date' => $doc->date->format('Y-m-d'),
                    'total' => round((float) $doc->total, 2),
                    'paid' => round((float) $paid, 2),
                    'balance' => round((float) $doc->total - (float) $paid, 2),
                    'status' => $doc->status,
                ];
            });

        return response()->json([
            'months' => $months,
            'total_invoiced' => round($totalInvoiced, 2),
            'total_collected' => round($totalCollected, 2),
            'collection_rate' => $collectionRate,
            'revenue_growth' => $growth,
            'invoices' => $invoices,
        ]);
    }

    // ─── 2. Outstanding & Aging ──────────────────────────────────

    public function outstandingAging(Request $request): JsonResponse
    {
        $invoices = Document::with('client')
            ->where('type', 'invoice')
            ->where('status', '!=', 'paid')
            ->whereNotNull('due_date')
            ->get();

        $bands = ['current' => [], '1_30' => [], '31_60' => [], '61_90' => [], '90_plus' => []];
        $bandTotals = ['current' => 0, '1_30' => 0, '31_60' => 0, '61_90' => 0, '90_plus' => 0];
        $today = now();

        foreach ($invoices as $inv) {
            $paid = $inv->payments()->sum('amount');
            $balance = round((float) $inv->total - (float) $paid, 2);
            if ($balance <= 0) continue;

            $daysOverdue = $today->diffInDays($inv->due_date, false);
            // daysOverdue is negative when past due
            $days = (int) abs(min(0, $daysOverdue));

            $band = match (true) {
                $daysOverdue >= 0 => 'current',
                $days <= 30 => '1_30',
                $days <= 60 => '31_60',
                $days <= 90 => '61_90',
                default => '90_plus',
            };

            $entry = [
                'id' => $inv->id,
                'document_number' => $inv->document_number,
                'client_name' => $inv->client?->name,
                'total' => round((float) $inv->total, 2),
                'paid' => round((float) $paid, 2),
                'balance' => $balance,
                'due_date' => $inv->due_date->format('Y-m-d'),
                'days_overdue' => $days,
            ];

            $bands[$band][] = $entry;
            $bandTotals[$band] += $balance;
        }

        return response()->json([
            'bands' => $bands,
            'band_totals' => array_map(fn ($v) => round($v, 2), $bandTotals),
            'total_outstanding' => round(array_sum($bandTotals), 2),
            'total_invoices' => count($invoices),
        ]);
    }

    // ─── 3. Client Statement ─────────────────────────────────────

    public function clientStatement(Request $request): JsonResponse
    {
        $request->validate(['client_id' => 'required|exists:clients,id']);
        [$start, $end] = $this->dateRange($request);

        $clientId = $request->input('client_id');
        $client = Client::findOrFail($clientId);

        // Invoices (debits)
        $invoices = Document::where('type', 'invoice')
            ->where('client_id', $clientId)
            ->whereBetween('date', [$start, $end])
            ->orderBy('date')
            ->get()
            ->map(fn ($doc) => [
                'date' => $doc->date->format('Y-m-d'),
                'type' => 'invoice',
                'reference' => $doc->document_number,
                'debit' => round((float) $doc->total, 2),
                'credit' => 0,
            ]);

        // Payments (credits)
        $payments = PaymentIn::whereHas('document', fn ($q) => $q->where('client_id', $clientId))
            ->whereBetween('payment_date', [$start, $end])
            ->orderBy('payment_date')
            ->get()
            ->map(fn ($pay) => [
                'date' => $pay->payment_date->format('Y-m-d'),
                'type' => 'payment',
                'reference' => $pay->reference ?? $pay->document?->document_number,
                'debit' => 0,
                'credit' => round((float) $pay->amount, 2),
            ]);

        // Merge and sort by date
        $entries = $invoices->concat($payments)
            ->sortBy('date')
            ->values();

        // Running balance
        $balance = 0;
        $entries = $entries->map(function ($entry) use (&$balance) {
            $balance += $entry['debit'] - $entry['credit'];
            $entry['balance'] = round($balance, 2);
            return $entry;
        });

        $totalDebit = $entries->sum('debit');
        $totalCredit = $entries->sum('credit');

        return response()->json([
            'client' => ['id' => $client->id, 'name' => $client->name, 'email' => $client->email],
            'entries' => $entries,
            'total_debit' => round($totalDebit, 2),
            'total_credit' => round($totalCredit, 2),
            'closing_balance' => round($totalDebit - $totalCredit, 2),
        ]);
    }

    // ─── 4. Payment Collection ───────────────────────────────────

    public function paymentCollection(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        // Method breakdown
        $byMethod = PaymentIn::whereBetween('payment_date', [$start, $end])
            ->selectRaw("payment_method, COUNT(*) as count, SUM(amount) as total")
            ->groupBy('payment_method')
            ->get()
            ->map(fn ($r) => [
                'method' => $r->payment_method ?? 'Unknown',
                'count' => (int) $r->count,
                'total' => round((float) $r->total, 2),
            ]);

        // Daily collection trend
        $daily = PaymentIn::whereBetween('payment_date', [$start, $end])
            ->selectRaw("DATE(payment_date) as day, SUM(amount) as total, COUNT(*) as count")
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($r) => [
                'day' => $r->day,
                'total' => round((float) $r->total, 2),
                'count' => (int) $r->count,
            ]);

        $totalCollected = $byMethod->sum('total');
        $totalTransactions = $byMethod->sum('count');

        // Supporting data: individual payments
        $payments = PaymentIn::with('document.client')
            ->whereBetween('payment_date', [$start, $end])
            ->orderByDesc('payment_date')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'payment_date' => $p->payment_date->format('Y-m-d'),
                'amount' => round((float) $p->amount, 2),
                'payment_method' => $p->payment_method,
                'reference' => $p->reference,
                'document_number' => $p->document?->document_number,
                'client_name' => $p->document?->client?->name,
            ]);

        return response()->json([
            'by_method' => $byMethod,
            'daily_trend' => $daily,
            'total_collected' => round($totalCollected, 2),
            'total_transactions' => $totalTransactions,
            'payments' => $payments,
        ]);
    }

    // ─── 5. Expense Report ───────────────────────────────────────

    public function expenseReport(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        // By sub-category with parent category
        $byCategory = Expense::with('subCategory.category')
            ->whereBetween('expense_date', [$start, $end])
            ->get()
            ->groupBy(fn ($e) => $e->subCategory?->category?->name ?? 'Uncategorized')
            ->map(function ($items, $category) {
                $subGroups = $items->groupBy(fn ($e) => $e->subCategory?->name ?? 'Other');
                return [
                    'category' => $category,
                    'total' => round($items->sum('amount'), 2),
                    'sub_categories' => $subGroups->map(fn ($sub, $name) => [
                        'name' => $name,
                        'total' => round($sub->sum('amount'), 2),
                        'count' => $sub->count(),
                    ])->values(),
                ];
            })->values();

        // Monthly trend
        $monthly = Expense::whereBetween('expense_date', [$start, $end])
            ->selectRaw("DATE_FORMAT(expense_date, '%Y-%m') as month, SUM(amount) as total")
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($r) => [
                'month' => Carbon::parse($r->month . '-01')->format('M Y'),
                'total' => round((float) $r->total, 2),
            ]);

        $totalExpenses = $byCategory->sum('total');

        // Supporting data: individual expenses
        $expenses = Expense::with('subCategory.category')
            ->whereBetween('expense_date', [$start, $end])
            ->orderByDesc('expense_date')
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'expense_date' => $e->expense_date->format('Y-m-d'),
                'description' => $e->description,
                'amount' => round((float) $e->amount, 2),
                'category' => $e->subCategory?->category?->name,
                'sub_category' => $e->subCategory?->name,
                'payment_method' => $e->payment_method,
                'reference' => $e->reference,
            ]);

        return response()->json([
            'by_category' => $byCategory,
            'monthly_trend' => $monthly,
            'total_expenses' => round($totalExpenses, 2),
            'expenses' => $expenses,
        ]);
    }

    // ─── 6. Profit & Loss ────────────────────────────────────────

    public function profitLoss(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        // Revenue = payments received
        $revenue = round((float) PaymentIn::whereBetween('payment_date', [$start, $end])->sum('amount'), 2);

        // Cost of bills / statutory
        $billPayments = round((float) PaymentOut::whereBetween('payment_date', [$start, $end])->sum('amount'), 2);

        // Expenses
        $expenses = round((float) Expense::whereBetween('expense_date', [$start, $end])->sum('amount'), 2);

        $totalCosts = round($billPayments + $expenses, 2);
        $netProfit = round($revenue - $totalCosts, 2);
        $margin = $revenue > 0 ? round(($netProfit / $revenue) * 100, 1) : 0;

        // Monthly breakdown
        $months = [];
        $cursor = $start->copy()->startOfMonth();
        while ($cursor->lte($end)) {
            $mStart = $cursor->copy()->startOfMonth();
            $mEnd = $cursor->copy()->endOfMonth();

            $mRevenue = round((float) PaymentIn::whereBetween('payment_date', [$mStart, $mEnd])->sum('amount'), 2);
            $mBills = round((float) PaymentOut::whereBetween('payment_date', [$mStart, $mEnd])->sum('amount'), 2);
            $mExpenses = round((float) Expense::whereBetween('expense_date', [$mStart, $mEnd])->sum('amount'), 2);

            $months[] = [
                'month' => $cursor->format('M Y'),
                'revenue' => $mRevenue,
                'bill_payments' => $mBills,
                'expenses' => $mExpenses,
                'net_profit' => round($mRevenue - $mBills - $mExpenses, 2),
            ];
            $cursor->addMonth();
        }

        // Supporting data: revenue entries (payments received)
        $revenueEntries = PaymentIn::with('document.client')
            ->whereBetween('payment_date', [$start, $end])
            ->orderByDesc('payment_date')
            ->get()
            ->map(fn ($p) => [
                'date' => $p->payment_date->format('Y-m-d'),
                'type' => 'revenue',
                'description' => 'Payment: ' . ($p->document?->document_number ?? $p->reference ?? '-'),
                'client' => $p->document?->client?->name,
                'amount' => round((float) $p->amount, 2),
            ]);

        // Bill payments
        $billEntries = PaymentOut::with('bill')
            ->whereBetween('payment_date', [$start, $end])
            ->orderByDesc('payment_date')
            ->get()
            ->map(fn ($p) => [
                'date' => $p->payment_date->format('Y-m-d'),
                'type' => 'bill_payment',
                'description' => 'Bill: ' . ($p->bill?->name ?? '-'),
                'client' => null,
                'amount' => round((float) $p->amount, 2),
            ]);

        // Expense entries
        $expenseEntries = Expense::with('subCategory.category')
            ->whereBetween('expense_date', [$start, $end])
            ->orderByDesc('expense_date')
            ->get()
            ->map(fn ($e) => [
                'date' => $e->expense_date->format('Y-m-d'),
                'type' => 'expense',
                'description' => $e->description ?: ($e->subCategory?->name ?? 'Expense'),
                'client' => null,
                'amount' => round((float) $e->amount, 2),
            ]);

        $entries = $revenueEntries->concat($billEntries)->concat($expenseEntries)
            ->sortByDesc('date')
            ->values();

        return response()->json([
            'revenue' => $revenue,
            'bill_payments' => $billPayments,
            'expenses' => $expenses,
            'total_costs' => $totalCosts,
            'net_profit' => $netProfit,
            'profit_margin' => $margin,
            'months' => $months,
            'entries' => $entries,
        ]);
    }

    // ─── 7. Statutory Compliance ─────────────────────────────────

    public function statutoryCompliance(Request $request): JsonResponse
    {
        $obligations = Statutory::with('billCategory')->where('is_active', true)->get();
        $today = now();

        $items = $obligations->map(function ($s) use ($today) {
            $daysUntilDue = (int) $today->startOfDay()->diffInDays($s->next_due_date, false);

            // Count bills paid on time vs late
            $bills = Bill::where('statutory_id', $s->id)->get();
            $paidOnTime = $bills->filter(fn ($b) => $b->paid_at && Carbon::parse($b->paid_at)->lte($b->due_date))->count();
            $paidLate = $bills->filter(fn ($b) => $b->paid_at && Carbon::parse($b->paid_at)->gt($b->due_date))->count();
            $unpaid = $bills->filter(fn ($b) => !$b->paid_at)->count();

            $status = match (true) {
                $daysUntilDue < 0 => 'overdue',
                $daysUntilDue <= $s->remind_days_before => 'due_soon',
                default => 'on_track',
            };

            return [
                'id' => $s->id,
                'name' => $s->name,
                'category' => $s->billCategory?->name,
                'cycle' => $s->cycle,
                'amount' => round((float) $s->amount, 2),
                'next_due_date' => $s->next_due_date->format('Y-m-d'),
                'days_until_due' => $daysUntilDue,
                'status' => $status,
                'paid_on_time' => $paidOnTime,
                'paid_late' => $paidLate,
                'unpaid' => $unpaid,
            ];
        });

        $summary = [
            'total_active' => $items->count(),
            'overdue' => $items->where('status', 'overdue')->count(),
            'due_soon' => $items->where('status', 'due_soon')->count(),
            'on_track' => $items->where('status', 'on_track')->count(),
            'compliance_rate' => $items->count() > 0
                ? round(($items->where('status', '!=', 'overdue')->count() / $items->count()) * 100, 1)
                : 100,
        ];

        return response()->json([
            'summary' => $summary,
            'obligations' => $items->sortBy('days_until_due')->values(),
        ]);
    }

    // ─── 8. Subscription Report ──────────────────────────────────

    public function subscriptionReport(Request $request): JsonResponse
    {
        // withTrashed() so a subscription left pointing at a since-merged/removed product
        // (e.g. the catalog de-duplication pass) still shows its real original name instead
        // of every such row collapsing into one indistinguishable "Unknown" — which the
        // frontend's product filter (a Select keyed by name) can't render more than once of.
        $subscriptions = ClientSubscription::with(['client', 'productService' => fn ($q) => $q->withTrashed()])->get();

        $byStatus = $subscriptions->groupBy('status')->map(fn ($g) => $g->count());

        $cycleMonths = [
            'monthly' => 1,
            'quarterly' => 3,
            'half_yearly' => 6,
            'yearly' => 12,
        ];

        $activeRevenue = $subscriptions->where('status', 'active')->sum(function ($sub) use ($cycleMonths) {
            $price = (float) ($sub->productService?->price ?? 0);
            $qty = (int) ($sub->quantity ?? 1);
            $cycle = $sub->productService?->billing_cycle ?? 'monthly';
            $months = $cycleMonths[$cycle] ?? 1;
            return ($price * $qty) / $months;
        });

        // Upcoming renewals (next 30 days)
        $renewals = $subscriptions->where('status', 'active')
            ->map(function ($sub) {
                $cycle = $sub->productService?->billing_cycle;
                $startDate = $sub->start_date;
                if (!$startDate || !$cycle) return null;

                $nextBill = Carbon::parse($startDate);
                $now = Carbon::now();
                while ($nextBill->lte($now)) {
                    $nextBill = match ($cycle) {
                        'weekly' => $nextBill->addWeek(),
                        'monthly' => $nextBill->addMonth(),
                        'quarterly' => $nextBill->addMonths(3),
                        'semi_annual' => $nextBill->addMonths(6),
                        'annual', 'yearly' => $nextBill->addYear(),
                        default => $nextBill->addMonth(),
                    };
                }

                return [
                    'client_name' => $sub->client?->name,
                    'product_name' => $sub->productService?->name,
                    'label' => $sub->label,
                    'next_bill_date' => $nextBill->format('Y-m-d'),
                    'price' => round((float) ($sub->productService?->price ?? 0) * ($sub->quantity ?? 1), 2),
                    'days_until' => (int) $now->diffInDays($nextBill, false),
                ];
            })
            ->filter()
            ->sortBy('next_bill_date')
            ->values();

        // Monthly forecast (sum of active subscription values)
        $monthlyForecast = round($activeRevenue, 2);

        // Product breakdown
        $byProduct = $subscriptions->groupBy('product_service_id')
            ->map(function ($group) {
                $product = $group->first()->productService;
                $unitPrice = (float) ($product?->price ?? 0);

                return [
                    'product_name' => $product?->name ?? 'Unknown',
                    'billing_cycle' => $product?->billing_cycle ?? 'monthly',
                    'unit_price' => round($unitPrice, 2),
                    'total_subscriptions' => $group->count(),
                    'active_count' => $group->where('status', 'active')->count(),
                    'suspended_count' => $group->where('status', 'suspended')->count(),
                    'pending_count' => $group->where('status', 'pending')->count(),
                    'total_revenue' => round($group->sum(fn ($sub) => $unitPrice * (int) ($sub->quantity ?? 1)), 2),
                    'clients' => $group->map(fn ($sub) => [
                        'client_name' => $sub->client?->name ?? 'Unknown',
                        'label' => $sub->label,
                        'quantity' => (int) ($sub->quantity ?? 1),
                        'status' => $sub->status,
                        'start_date' => $sub->start_date?->format('Y-m-d'),
                        'line_total' => round($unitPrice * (int) ($sub->quantity ?? 1), 2),
                    ])->values(),
                ];
            })
            ->sortByDesc('total_subscriptions')
            ->values();

        // Yearly collection forecast — which months each subscription actually bills
        $year = Carbon::now()->year;
        $yearStart = Carbon::create($year, 1, 1);
        $yearEnd = Carbon::create($year, 12, 31);
        $monthlyCollection = array_fill(1, 12, 0.0);

        foreach ($subscriptions->where('status', 'active') as $sub) {
            $cycle = $sub->productService?->billing_cycle;
            $startDate = $sub->start_date;
            if (!$startDate || !$cycle) continue;

            $price = (float) ($sub->productService?->price ?? 0);
            $qty = (int) ($sub->quantity ?? 1);
            $amount = $price * $qty;

            // Walk billing dates through the year
            $billDate = Carbon::parse($startDate);

            // Advance to the first billing date in or after year start
            while ($billDate->lt($yearStart)) {
                $billDate = match ($cycle) {
                    'weekly' => $billDate->copy()->addWeek(),
                    'monthly' => $billDate->copy()->addMonth(),
                    'quarterly' => $billDate->copy()->addMonths(3),
                    'half_yearly', 'semi_annual' => $billDate->copy()->addMonths(6),
                    'annual', 'yearly' => $billDate->copy()->addYear(),
                    default => $billDate->copy()->addMonth(),
                };
            }

            // Collect all billing months within the year
            while ($billDate->lte($yearEnd)) {
                $monthlyCollection[$billDate->month] += $amount;
                $billDate = match ($cycle) {
                    'weekly' => $billDate->copy()->addWeek(),
                    'monthly' => $billDate->copy()->addMonth(),
                    'quarterly' => $billDate->copy()->addMonths(3),
                    'half_yearly', 'semi_annual' => $billDate->copy()->addMonths(6),
                    'annual', 'yearly' => $billDate->copy()->addYear(),
                    default => $billDate->copy()->addMonth(),
                };
            }
        }

        $yearlyForecast = collect($monthlyCollection)->map(function ($total, $month) use ($year) {
            return [
                'month' => Carbon::create($year, $month, 1)->format('M'),
                'month_num' => $month,
                'amount' => round($total, 2),
            ];
        })->values();

        $yearlyTotal = round(array_sum($monthlyCollection), 2);

        return response()->json([
            'by_status' => [
                'active' => (int) ($byStatus['active'] ?? 0),
                'suspended' => (int) ($byStatus['suspended'] ?? 0),
                'pending' => (int) ($byStatus['pending'] ?? 0),
                'cancelled' => (int) ($byStatus['cancelled'] ?? 0),
            ],
            'total_subscriptions' => $subscriptions->count(),
            'active_monthly_revenue' => round($activeRevenue, 2),
            'monthly_forecast' => $monthlyForecast,
            'upcoming_renewals' => $renewals,
            'by_product' => $byProduct,
            'yearly_forecast' => $yearlyForecast,
            'yearly_total' => $yearlyTotal,
        ]);
    }

    // ─── 9. Collection Effectiveness ─────────────────────────────

    public function collectionEffectiveness(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        $followups = Followup::whereBetween('call_date', [$start, $end])->get();

        $totalFollowups = $followups->count();

        // Outcome breakdown
        $byOutcome = $followups->groupBy('outcome')->map(fn ($g) => $g->count());

        // Promise fulfillment: followups with outcome=promised that have payments near promise_date
        $promises = $followups->where('outcome', 'promised')->filter(fn ($f) => $f->promise_date);
        $fulfilled = 0;

        foreach ($promises as $f) {
            $hasPay = PaymentIn::whereHas('document', fn ($q) => $q->where('client_id', $f->client_id))
                ->whereBetween('payment_date', [
                    $f->promise_date->copy()->subDays(3),
                    $f->promise_date->copy()->addDays(7),
                ])
                ->exists();
            if ($hasPay) $fulfilled++;
        }

        $promiseCount = $promises->count();
        $fulfillmentRate = $promiseCount > 0
            ? round(($fulfilled / $promiseCount) * 100, 1)
            : 0;

        // Monthly trend
        $monthly = $followups->groupBy(fn ($f) => $f->call_date->format('Y-m'))
            ->sortKeys()
            ->map(function ($group, $month) {
                return [
                    'month' => Carbon::parse($month . '-01')->format('M Y'),
                    'total' => $group->count(),
                    'promised' => $group->where('outcome', 'promised')->count(),
                    'paid' => $group->where('outcome', 'paid')->count(),
                    'no_answer' => $group->where('outcome', 'no_answer')->count(),
                ];
            })->values();

        // Supporting data: individual follow-ups
        $followupList = Followup::with(['client', 'document', 'user'])
            ->whereBetween('call_date', [$start, $end])
            ->orderByDesc('call_date')
            ->get()
            ->map(fn ($f) => [
                'id' => $f->id,
                'call_date' => $f->call_date->format('Y-m-d'),
                'client_name' => $f->client?->name,
                'document_number' => $f->document?->document_number,
                'outcome' => $f->outcome,
                'notes' => $f->notes,
                'promise_date' => $f->promise_date?->format('Y-m-d'),
                'promise_amount' => $f->promise_amount ? round((float) $f->promise_amount, 2) : null,
                'agent' => $f->user?->name,
                'status' => $f->status,
            ]);

        return response()->json([
            'total_followups' => $totalFollowups,
            'by_outcome' => $byOutcome,
            'promise_count' => $promiseCount,
            'promises_fulfilled' => $fulfilled,
            'fulfillment_rate' => $fulfillmentRate,
            'monthly_trend' => $monthly,
            'followups' => $followupList,
        ]);
    }

    // ─── 10. Satisfaction Report ────────────────────────────────

    public function satisfactionReport(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        $calls = SatisfactionCall::with(['client', 'user'])
            ->whereBetween('scheduled_date', [$start, $end])
            ->get();

        $completed = $calls->where('status', 'completed');

        // Monthly breakdown
        $monthly = $calls->groupBy(fn ($c) => $c->scheduled_date->format('Y-m'))
            ->sortKeys()
            ->map(function ($group, $month) {
                $done = $group->where('status', 'completed');
                return [
                    'month' => Carbon::parse($month . '-01')->format('M Y'),
                    'calls_made' => $done->count(),
                    'total_scheduled' => $group->count(),
                    'avg_rating' => $done->whereNotNull('rating')->avg('rating')
                        ? round((float) $done->whereNotNull('rating')->avg('rating'), 1)
                        : null,
                ];
            })->values();

        // Outcome distribution
        $byOutcome = $completed->groupBy('outcome')->map(fn ($g, $outcome) => [
            'outcome' => $outcome,
            'count' => $g->count(),
            'avg_rating' => $g->whereNotNull('rating')->avg('rating')
                ? round((float) $g->whereNotNull('rating')->avg('rating'), 1)
                : null,
        ])->values();

        // Stats
        $totalCalls = $calls->count();
        $totalCompleted = $completed->count();
        $avgRating = $completed->whereNotNull('rating')->avg('rating');
        $satisfiedCount = $completed->where('outcome', 'satisfied')->count();
        $complaintCount = $completed->where('outcome', 'complaint')->count();

        $appointmentRequested = $completed->where('appointment_requested', true);
        $appointmentCount = $appointmentRequested->count();
        $appointmentPending = $appointmentRequested->where('appointment_status', 'pending')->count();
        $appointmentCompleted = $appointmentRequested->where('appointment_status', 'completed')->count();

        $stats = [
            'total_scheduled' => $totalCalls,
            'total_completed' => $totalCompleted,
            'completion_rate' => $totalCalls > 0 ? round(($totalCompleted / $totalCalls) * 100, 1) : 0,
            'avg_rating' => $avgRating ? round((float) $avgRating, 1) : null,
            'satisfaction_rate' => $totalCompleted > 0
                ? round(($satisfiedCount / $totalCompleted) * 100, 1)
                : 0,
            'complaint_rate' => $totalCompleted > 0
                ? round(($complaintCount / $totalCompleted) * 100, 1)
                : 0,
            'appointments_total' => $appointmentCount,
            'appointments_pending' => $appointmentPending,
            'appointments_completed' => $appointmentCompleted,
        ];

        // Detail list
        $details = $calls->sortByDesc('scheduled_date')->values()->map(fn ($c) => [
            'id' => $c->id,
            'scheduled_date' => $c->scheduled_date->format('Y-m-d'),
            'client_name' => $c->client?->name,
            'assigned_to' => $c->user?->name,
            'outcome' => $c->outcome,
            'rating' => $c->rating,
            'feedback' => $c->feedback,
            'status' => $c->status,
            'month_key' => $c->month_key,
            'appointment_requested' => $c->appointment_requested,
            'appointment_date' => $c->appointment_date?->format('Y-m-d'),
            'appointment_notes' => $c->appointment_notes,
            'appointment_status' => $c->appointment_status,
        ]);

        return response()->json([
            'stats' => $stats,
            'monthly' => $monthly,
            'by_outcome' => $byOutcome,
            'calls' => $details,
        ]);
    }

    // ─── 11. Communication Log ───────────────────────────────────

    public function communicationLog(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);

        $logs = CommunicationLog::whereBetween('created_at', [$start, $end])->get();

        // By channel
        $byChannel = $logs->groupBy('channel')->map(function ($group, $channel) {
            $sent = $group->where('status', 'sent')->count();
            $failed = $group->where('status', 'failed')->count();
            $total = $group->count();
            // Only SMS/WhatsApp through MoSMS carry a real delivery_status today (email
            // and direct-Meta/other-gateway sends have none — excluded from this rate
            // rather than silently counted as "not delivered").
            $tracked = $group->whereNotNull('delivery_status')->count();
            $delivered = $group->where('delivery_status', 'delivered')->count();
            return [
                'channel' => $channel,
                'total' => $total,
                'sent' => $sent,
                'failed' => $failed,
                // Kept for backwards compatibility — this is "API call succeeded", not real delivery.
                'delivery_rate' => $total > 0 ? round(($sent / $total) * 100, 1) : 0,
                'delivery_tracked' => $tracked,
                'delivered' => $delivered,
                'real_delivery_rate' => $tracked > 0 ? round(($delivered / $tracked) * 100, 1) : null,
            ];
        })->values();

        // By type
        $byType = $logs->groupBy('type')->map(function ($group, $type) {
            return [
                'type' => $type,
                'total' => $group->count(),
                'sent' => $group->where('status', 'sent')->count(),
                'failed' => $group->where('status', 'failed')->count(),
            ];
        })->values();

        // Daily volume
        $daily = $logs->groupBy(fn ($l) => $l->created_at->format('Y-m-d'))
            ->sortKeys()
            ->map(fn ($group, $day) => [
                'day' => $day,
                'total' => $group->count(),
                'sent' => $group->where('status', 'sent')->count(),
                'failed' => $group->where('status', 'failed')->count(),
            ])->values();

        $totalSent = $logs->where('status', 'sent')->count();
        $totalFailed = $logs->where('status', 'failed')->count();
        $total = $logs->count();
        $totalTracked = $logs->whereNotNull('delivery_status')->count();
        $totalDelivered = $logs->where('delivery_status', 'delivered')->count();

        // Supporting data: individual messages
        $messages = CommunicationLog::with('client')
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->map(fn ($l) => [
                'id' => $l->id,
                'created_at' => $l->created_at->format('Y-m-d H:i'),
                'channel' => $l->channel,
                'type' => $l->type,
                'recipient' => $l->recipient,
                'client_name' => $l->client?->name,
                'subject' => $l->subject,
                'status' => $l->status,
                'error' => $l->error,
                'delivery_status' => $l->delivery_status,
                'delivered_at' => $l->delivered_at?->format('Y-m-d H:i'),
                'delivery_error' => $l->delivery_error,
            ]);

        return response()->json([
            'by_channel' => $byChannel,
            'by_type' => $byType,
            'daily_volume' => $daily,
            'total' => $total,
            'total_sent' => $totalSent,
            'total_failed' => $totalFailed,
            'overall_delivery_rate' => $total > 0 ? round(($totalSent / $total) * 100, 1) : 0,
            'total_delivery_tracked' => $totalTracked,
            'total_delivered' => $totalDelivered,
            'overall_real_delivery_rate' => $totalTracked > 0 ? round(($totalDelivered / $totalTracked) * 100, 1) : null,
            'messages' => $messages,
        ]);
    }

    /**
     * System Verifications report — per-system completion stats for the
     * selected period. Defaults to current month.
     *
     * For each active assigned system: total possible days in period,
     * days completed (ok + issue counts), days missed (no report), and
     * the issue-rate breakdown. Shows admins who's keeping up and who
     * has gaps.
     */
    public function systemVerificationsReport(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);
        $tenantId = auth()->user()->tenant_id;

        // Inclusive day count between start and end.
        $totalDays = $start->diffInDays($end) + 1;

        $systems = SystemVerification::query()
            ->with('assignedUser:id,name')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $rows = $systems->map(function ($sv) use ($start, $end, $totalDays) {
            $reports = SystemVerificationReport::query()
                ->where('system_verification_id', $sv->id)
                ->whereBetween('report_date', [$start->toDateString(), $end->toDateString()])
                ->selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->pluck('count', 'status');

            $okCount = (int) ($reports['ok'] ?? 0);
            $issueCount = (int) ($reports['issue'] ?? 0);
            $completed = $okCount + $issueCount;
            $missed = max(0, $totalDays - $completed);

            return [
                'system_id' => $sv->id,
                'system_name' => $sv->name,
                'domain_name' => $sv->domain_name,
                'assigned_user' => $sv->assignedUser ? [
                    'id' => $sv->assignedUser->id,
                    'name' => $sv->assignedUser->name,
                ] : null,
                'total_days' => $totalDays,
                'completed_days' => $completed,
                'ok_count' => $okCount,
                'issue_count' => $issueCount,
                'missed_days' => $missed,
                'submission_rate' => $totalDays > 0 ? round(($completed / $totalDays) * 100, 1) : 0,
            ];
        })->values();

        // Per-staff rollup
        $byStaff = $rows
            ->filter(fn ($r) => $r['assigned_user'])
            ->groupBy(fn ($r) => $r['assigned_user']['name'])
            ->map(function ($group, $name) use ($totalDays) {
                $systemCount = $group->count();
                return [
                    'staff_name' => $name,
                    'systems_assigned' => $systemCount,
                    'total_days_possible' => $totalDays * $systemCount,
                    'completed_days' => $group->sum('completed_days'),
                    'missed_days' => $group->sum('missed_days'),
                    'issue_count' => $group->sum('issue_count'),
                    'submission_rate' => ($totalDays * $systemCount) > 0
                        ? round(($group->sum('completed_days') / ($totalDays * $systemCount)) * 100, 1)
                        : 0,
                ];
            })
            ->sortByDesc('submission_rate')
            ->values();

        return response()->json([
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'total_days' => $totalDays,
            'systems' => $rows,
            'by_staff' => $byStaff,
        ]);
    }

    /**
     * System Records report — daily breakdown for the selected period.
     *
     * One SQL aggregation joined across systems + system_properties, then PHP
     * nests the rows into:
     *   days[] = { date, day_total, systems[] = { name, subtotal, properties[] = { name, total } } }
     *   system_totals[] = { name, total }      // for the whole period
     *   grand_total                            // sum of all rows
     */
    public function systemRecordsReport(Request $request): JsonResponse
    {
        [$start, $end] = $this->dateRange($request);
        $tenantId = auth()->user()->tenant_id;

        $rows = DB::table('system_records as sr')
            ->join('systems as s', 's.id', '=', 'sr.system_id')
            ->join('system_properties as sp', 'sp.id', '=', 'sr.system_property_id')
            ->where('sr.tenant_id', $tenantId)
            ->whereNull('sr.deleted_at')
            ->where('sr.type', 'deposit')
            ->whereBetween('sr.record_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('sr.record_date, s.name as system_name, sp.name as system_property_name, SUM(sr.amount) as total')
            ->groupBy('sr.record_date', 's.name', 'sp.name')
            ->orderBy('sr.record_date')
            ->orderBy('s.name')
            ->orderBy('sp.name')
            ->get();

        // Day → System → Property tree.
        $days = collect($rows)
            ->groupBy('record_date')
            ->map(fn ($dayRows, $date) => [
                'date' => is_string($date) ? substr($date, 0, 10) : (string) $date,
                'day_total' => round((float) $dayRows->sum('total'), 2),
                'systems' => $dayRows
                    ->groupBy('system_name')
                    ->map(fn ($sysRows, $sysName) => [
                        'name' => $sysName,
                        'subtotal' => round((float) $sysRows->sum('total'), 2),
                        'properties' => $sysRows->map(fn ($r) => [
                            'name' => $r->system_property_name,
                            'total' => round((float) $r->total, 2),
                        ])->values(),
                    ])
                    ->values(),
            ])
            ->values();

        // Per-system totals across the whole period.
        $systemTotals = collect($rows)
            ->groupBy('system_name')
            ->map(fn ($sysRows, $sysName) => [
                'name' => $sysName,
                'total' => round((float) $sysRows->sum('total'), 2),
            ])
            ->sortByDesc('total')
            ->values();

        $grandTotal = round((float) collect($rows)->sum('total'), 2);

        return response()->json([
            'period_start' => $start->toDateString(),
            'period_end'   => $end->toDateString(),
            'days'         => $days,
            'system_totals'=> $systemTotals,
            'grand_total'  => $grandTotal,
        ]);
    }

    // ─── Bank Balance Statement ──────────────────────────────────
    /**
     * A running balance for one bank account: opening balance (the
     * account's opening_balance plus the net of everything before the
     * range), then every record in range with a running balance attached,
     * then a closing balance. Mirrors PettyCashAccount::balances()'s
     * two-SUM(CASE) shape rather than a cached/mutated balance column —
     * nothing else ever needs to gate on this balance, so a live
     * computation avoids any locking/reconciliation complexity.
     */
    public function bankBalanceStatement(Request $request): JsonResponse
    {
        return response()->json($this->buildBankBalanceStatement($request));
    }

    public function bankBalanceStatementPdf(Request $request)
    {
        $report = $this->buildBankBalanceStatement($request);
        $tenant = \App\Models\Tenant::find(auth()->user()->tenant_id);

        $pdf = app(\App\Services\PdfService::class)->generateBankBalanceStatement($tenant, $report);

        $safeBank = preg_replace('/[^A-Za-z0-9]+/', '-', $report['bank_account']['bank_name']);
        return $pdf->download("bank-balance-statement-{$safeBank}-{$report['period_start']}-to-{$report['period_end']}.pdf");
    }

    private function buildBankBalanceStatement(Request $request): array
    {
        $request->validate(['bank_account_id' => 'required|uuid']);
        [$start, $end] = $this->dateRange($request);
        $tenantId = auth()->user()->tenant_id;

        $bankAccount = BankAccount::where('tenant_id', $tenantId)
            ->findOrFail($request->bank_account_id);

        $prior = DB::table('system_records')
            ->where('bank_account_id', $bankAccount->id)
            ->whereNull('deleted_at')
            ->where('record_date', '<', $start->toDateString())
            // opening_balance_date set = opening_balance is already "as of"
            // that date, so records before it are already baked in — only
            // count records from that date up to the report's start to
            // avoid double-counting them. Null = old behavior (treat
            // opening_balance as before all time, sum everything prior).
            ->when($bankAccount->opening_balance_date, fn ($q) => $q
                ->where('record_date', '>=', $bankAccount->opening_balance_date->toDateString()))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN type = 'deposit' THEN amount ELSE 0 END), 0) AS additions,
                COALESCE(SUM(CASE WHEN type IN ('withdraw', 'charge') THEN amount ELSE 0 END), 0) AS subtractions
            ")->first();

        $openingBalance = round(
            (float) $bankAccount->opening_balance + (float) $prior->additions - (float) $prior->subtractions,
            2
        );

        $records = DB::table('system_records as sr')
            ->join('systems as s', 's.id', '=', 'sr.system_id')
            ->join('system_properties as sp', 'sp.id', '=', 'sr.system_property_id')
            ->where('sr.bank_account_id', $bankAccount->id)
            ->whereNull('sr.deleted_at')
            ->whereBetween('sr.record_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('sr.id, sr.record_date, sr.type, sr.amount, sr.notes, s.name as system_name, sp.name as system_property_name')
            ->orderBy('sr.record_date')
            ->orderBy('sr.created_at')
            ->get();

        $running = $openingBalance;
        $totalDeposits = 0.0;
        $totalWithdrawals = 0.0;
        $totalCharges = 0.0;

        $rows = $records->map(function ($r) use (&$running, &$totalDeposits, &$totalWithdrawals, &$totalCharges) {
            $amount = (float) $r->amount;
            $signed = $r->type === 'deposit' ? $amount : -$amount;
            $running = round($running + $signed, 2);

            if ($r->type === 'deposit') $totalDeposits += $amount;
            elseif ($r->type === 'withdraw') $totalWithdrawals += $amount;
            else $totalCharges += $amount;

            return [
                'id' => $r->id,
                'record_date' => substr($r->record_date, 0, 10),
                'type' => $r->type,
                'system_name' => $r->system_name,
                'system_property_name' => $r->system_property_name,
                'amount' => round($amount, 2),
                'signed_amount' => round($signed, 2),
                'running_balance' => $running,
                'notes' => $r->notes,
            ];
        })->values();

        return [
            'bank_account' => [
                'id' => $bankAccount->id,
                'bank_name' => $bankAccount->bank_name,
                'account_number' => $bankAccount->account_number,
            ],
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'opening_balance' => $openingBalance,
            'opening_balance_date' => $bankAccount->opening_balance_date?->format('Y-m-d'),
            'rows' => $rows,
            'closing_balance' => $running,
            'total_deposits' => round($totalDeposits, 2),
            'total_withdrawals' => round($totalWithdrawals, 2),
            'total_charges' => round($totalCharges, 2),
        ];
    }
}
