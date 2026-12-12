<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Expense;
use App\Models\PaymentIn;
use App\Models\PaymentOut;
use App\Models\PettyCashTransaction;
use App\Models\SystemRecord;
use App\Models\SystemRecordExpense;
use App\Models\TicketAttachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use ZipArchive;

/**
 * Read-only cross-module view of every uploaded file in the system (expense
 * receipts/vouchers, system record receipts, bill payment receipts, payment
 * proofs, petty cash vouchers, broadcast media, ticket attachments) — so
 * staff can browse and export them from one place instead of hunting
 * through each module's own page. Each source's own permission still gates
 * its module normally; this only reads what the tenant already has.
 */
class ArchiveController extends Controller
{
    /** source key => [label, path column => file-type label, date column, reference column, categorized]. */
    private const SOURCES = [
        'expenses' => [
            'label' => 'Expenses', 'model' => Expense::class,
            'paths' => ['attachment_path' => 'Receipt', 'voucher_attachment_path' => 'Signed voucher'],
            'date' => 'expense_date', 'ref' => 'description', 'categorized' => true,
        ],
        'system_records' => [
            'label' => 'System Records', 'model' => SystemRecord::class,
            'paths' => ['receipt_attachment_path' => 'Receipt'],
            'date' => 'record_date', 'ref' => 'notes', 'categorized' => false,
        ],
        'system_record_expenses' => [
            'label' => 'Withdraw Usage', 'model' => SystemRecordExpense::class,
            'paths' => ['attachment_path' => 'Receipt'],
            'date' => 'expense_date', 'ref' => 'description', 'categorized' => false,
        ],
        'payments_out' => [
            'label' => 'Bill Payments', 'model' => PaymentOut::class,
            'paths' => ['receipt_path' => 'Receipt'],
            'date' => 'payment_date', 'ref' => 'reference', 'categorized' => false,
        ],
        'payments_in' => [
            'label' => 'Payment Proofs', 'model' => PaymentIn::class,
            'paths' => ['attachment_path' => 'Proof'],
            'date' => 'payment_date', 'ref' => 'reference', 'categorized' => false,
        ],
        'petty_cash' => [
            'label' => 'Petty Cash Vouchers', 'model' => PettyCashTransaction::class,
            'paths' => ['voucher_attachment_path' => 'Voucher'],
            'date' => 'transaction_date', 'ref' => 'reference', 'categorized' => false,
        ],
        'broadcast' => [
            'label' => 'Broadcast Media', 'model' => Broadcast::class,
            'paths' => ['whatsapp_image_path' => 'Image'],
            'date' => 'created_at', 'ref' => 'subject', 'categorized' => false,
        ],
        'tickets' => [
            'label' => 'Support Ticket Attachments', 'model' => TicketAttachment::class,
            'paths' => ['path' => 'Attachment'],
            'date' => 'created_at', 'ref' => 'original_name', 'categorized' => false,
        ],
    ];

    /** Rows with at least one of this source's file columns set (tenant-scoped automatically via the model). */
    private function baseQuery(string $key)
    {
        $meta = self::SOURCES[$key];
        $query = $meta['model']::query();
        $query->where(function ($w) use ($meta) {
            foreach (array_keys($meta['paths']) as $col) {
                $w->orWhereNotNull($col);
            }
        });

        return $query;
    }

    public function folders(Request $request)
    {
        $folders = [];
        foreach (self::SOURCES as $key => $meta) {
            $folder = ['key' => $key, 'label' => $meta['label'], 'count' => (clone $this->baseQuery($key))->count()];
            if ($meta['categorized']) {
                $folder['subfolders'] = $this->expenseCategoryBreakdown();
            }
            $folders[] = $folder;
        }

        return response()->json(['data' => $folders, 'total' => array_sum(array_column($folders, 'count'))]);
    }

    /** Expenses-only: how many filed-with-an-attachment expenses sit under each expense category. */
    private function expenseCategoryBreakdown(): array
    {
        $rows = Expense::query()
            ->where(fn ($w) => $w->whereNotNull('attachment_path')->orWhereNotNull('voucher_attachment_path'))
            ->leftJoin('sub_expense_categories', 'sub_expense_categories.id', '=', 'expenses.sub_expense_category_id')
            ->leftJoin('expense_categories', 'expense_categories.id', '=', 'sub_expense_categories.expense_category_id')
            ->selectRaw('expense_categories.id as category_id, expense_categories.name as category_name, count(*) as cnt')
            ->groupBy('expense_categories.id', 'expense_categories.name')
            ->get();

        return $rows->map(fn ($r) => [
            'id'    => $r->category_id ?? 'uncategorized',
            'name'  => $r->category_name ?? 'Uncategorized',
            'count' => (int) $r->cnt,
        ])->sortBy('name')->values()->all();
    }

    public function files(Request $request)
    {
        $data = $request->validate([
            'source'      => ['required', 'string', Rule::in(array_keys(self::SOURCES))],
            'category_id' => ['nullable', 'string'],
            'search'      => ['nullable', 'string', 'max:255'],
            'per_page'    => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $key = $data['source'];
        $meta = self::SOURCES[$key];
        $query = $this->applyFilters($this->baseQuery($key), $key, $meta, $data);

        $rows = $query->orderByDesc($meta['date'])->paginate($data['per_page'] ?? 25);

        $files = collect($rows->items())->flatMap(fn ($row) => $this->rowToFiles($key, $meta, $row))->values();

        return response()->json([
            'data' => $files,
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(), 'row_total' => $rows->total()],
        ]);
    }

    private function applyFilters($query, string $key, array $meta, array $data)
    {
        if ($key === 'expenses' && !empty($data['category_id'])) {
            $query->leftJoin('sub_expense_categories', 'sub_expense_categories.id', '=', 'expenses.sub_expense_category_id');
            if ($data['category_id'] === 'uncategorized') {
                $query->whereNull('sub_expense_categories.expense_category_id');
            } else {
                $query->where('sub_expense_categories.expense_category_id', $data['category_id']);
            }
            $query->select('expenses.*');
        }

        if (!empty($data['search']) && $meta['ref']) {
            $query->where($meta['ref'], 'like', '%' . $data['search'] . '%');
        }

        return $query;
    }

    private function rowToFiles(string $key, array $meta, $row): array
    {
        $files = [];
        foreach ($meta['paths'] as $col => $fileType) {
            $path = $row->{$col} ?? null;
            if (!$path) {
                continue;
            }
            $date = $row->{$meta['date']} ?? null;
            $files[] = [
                'id'        => "{$key}:{$row->id}:{$col}",
                'source'    => $key,
                'source_label' => $meta['label'],
                'file_type' => $fileType,
                'file_name' => basename($path),
                'url'       => $this->urlFor($key, $col, $path, $row),
                'is_private' => $this->isPrivate($key, $col, $path),
                'date'      => $date ? (\is_string($date) ? $date : $date->format('Y-m-d')) : null,
                'reference' => $meta['ref'] ? (string) ($row->{$meta['ref']} ?? '') : null,
            ];
        }

        return $files;
    }

    private function isPrivate(string $key, string $col, string $path): bool
    {
        if ($key === 'tickets') {
            return true;
        }
        if ($key === 'payments_in' && str_starts_with($path, 'payment-proofs/')) {
            return true;
        }

        return false;
    }

    private function urlFor(string $key, string $col, string $path, $row): string
    {
        if ($this->isPrivate($key, $col, $path)) {
            return "/archive/download/{$key}/{$row->id}/{$col}";
        }

        return asset('storage/' . $path);
    }

    /** Stream a single private-disk file (tickets, or payment-proofs/* payment-in proofs) through this one endpoint. */
    public function download(Request $request, string $source, string $id, string $column)
    {
        abort_unless(array_key_exists($source, self::SOURCES), 404);
        $meta = self::SOURCES[$source];
        abort_unless(array_key_exists($column, $meta['paths']), 404);

        $row = $meta['model']::query()->whereKey($id)->first();
        abort_unless($row, 404);

        $path = $row->{$column} ?? null;
        abort_unless($path && $this->isPrivate($source, $column, $path), 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path);
    }

    /** Zip every file currently matching the given source/category/search and stream it down. Capped to avoid runaway disk/memory use on this box. */
    public function export(Request $request)
    {
        $data = $request->validate([
            'source'      => ['required', 'string', Rule::in(array_keys(self::SOURCES))],
            'category_id' => ['nullable', 'string'],
            'search'      => ['nullable', 'string', 'max:255'],
        ]);

        $key = $data['source'];
        $meta = self::SOURCES[$key];
        $query = $this->applyFilters($this->baseQuery($key), $key, $meta, $data);

        $rows = $query->orderByDesc($meta['date'])->limit(2000)->get();
        $files = $rows->flatMap(fn ($row) => $this->rowToFiles($key, $meta, $row))->values();

        abort_if($files->isEmpty(), 404, 'No files match this folder.');

        $zipPath = storage_path('app/tmp-archive-' . uniqid() . '.zip');
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $usedNames = [];
        foreach ($files as $f) {
            $disk = $f['is_private'] ? 'local' : 'public';
            // 'url' is a public asset URL or our own /archive/download route for private
            // files — re-derive the stored path from id ("source:row_id:column") instead.
            [, $rowId, $column] = explode(':', $f['id'], 3);
            $row = $rows->firstWhere('id', $rowId);
            $path = $row?->{$column};
            if (!$path || !Storage::disk($disk)->exists($path)) {
                continue;
            }

            $baseName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $f['date'] . '_' . $f['file_type'] . '_' . basename($path));
            $name = $baseName;
            $n = 1;
            while (isset($usedNames[$name])) {
                $name = $n . '_' . $baseName;
                $n++;
            }
            $usedNames[$name] = true;

            $zip->addFile(Storage::disk($disk)->path($path), $name);
        }

        $zip->close();

        return response()->download($zipPath, $meta['label'] . '.zip')->deleteFileAfterSend(true);
    }
}
