<?php

namespace App\Http\Controllers;

use App\Models\Household;
use App\Models\ReliefDistribution;
use App\Models\ReliefItem;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReliefController extends Controller
{
    private const TIMEZONE = 'Asia/Manila';

    public function items(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        return ReliefItem::with('stockBatches')->orderBy('name')->get();
    }

    // adds a new kind of relief item with the quantity received
    public function storeItem(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $data = $request->validate([
            'name'     => 'required|string|max:100|unique:relief_items,name',
            'unit'     => 'required|string|max:30',
            'quantity' => 'required|integer|min:1|max:1000000',
            'expires_on' => $this->expiryRule(),
        ], [
            'name.unique' => 'This item is already in the list. Choose it from the list to add stock.',
        ]);

        $item = DB::transaction(function () use ($data) {
            $item = ReliefItem::create([
                'name' => $data['name'],
                'unit' => $data['unit'],
                'quantity_in_stock' => $data['quantity'],
            ]);
            $this->recordDatedBatch($item, $data);

            return $item;
        });

        return response()->json($item->load('stockBatches'), 201);
    }

    // adds newly received goods to the stock of an item
    public function addStock(Request $request, ReliefItem $reliefItem)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $data = $request->validate([
            'quantity' => 'required|integer|min:1|max:1000000',
            'expires_on' => $this->expiryRule(),
        ]);

        $item = DB::transaction(function () use ($reliefItem, $data) {
            $item = ReliefItem::lockForUpdate()->findOrFail($reliefItem->id);
            $item->increment('quantity_in_stock', $data['quantity']);
            $this->recordDatedBatch($item, $data);

            return $item;
        });

        return $item->load('stockBatches');
    }

    private function expiryRule(): string
    {
        return 'nullable|date_format:Y-m-d|after_or_equal:'.today(self::TIMEZONE)->toDateString();
    }

    private function recordDatedBatch(ReliefItem $item, array $data): void
    {
        if (isset($data['expires_on'])) {
            $item->stockBatches()->create([
                'expires_on' => $data['expires_on'],
                'quantity_remaining' => $data['quantity'],
            ]);
        }
    }

    public function coverage(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        // Keep single-date requests working for existing clients.
        $data = $request->filled('date') && ! $request->hasAny(['from', 'to'])
            ? $request->validate(['date' => 'required|date_format:Y-m-d'])
            : $request->validate([
                'from' => 'required|date_format:Y-m-d',
                'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            ]);
        $start = Carbon::parse($data['from'] ?? $data['date'], self::TIMEZONE)->startOfDay();
        $end = Carbon::parse($data['to'] ?? $data['date'], self::TIMEZONE)->startOfDay()->addDay();

        $query = ReliefDistribution::query()
            ->join('households', 'households.id', '=', 'relief_distributions.household_id')
            ->where('distributed_at', '>=', $start->utc())
            ->where('distributed_at', '<', $end->utc())
            ->selectRaw('COALESCE(relief_distributions.purok, households.purok) AS served_purok');

        if (! $request->boolean('summary')) {
            return $query->distinct()->orderBy('served_purok')->pluck('served_purok');
        }

        $rows = $query->join('relief_items', 'relief_items.id', '=', 'relief_distributions.relief_item_id')
            ->addSelect('relief_items.id as item_id', 'relief_items.name', 'relief_items.unit')
            ->selectRaw('COUNT(*) AS release_count, SUM(relief_distributions.quantity) AS released_quantity')
            ->groupBy('served_purok', 'relief_items.id', 'relief_items.name', 'relief_items.unit')
            ->orderBy('relief_items.name')
            ->toBase()
            ->get();

        return [
            'release_count' => (int) $rows->sum('release_count'),
            'puroks' => $rows->groupBy('served_purok')->sortKeys()->map(fn ($group, $purok) => [
                'purok' => (int) $purok,
                'release_count' => (int) $group->sum('release_count'),
            ])->values(),
            'items' => $rows->groupBy('item_id')->map(fn ($group, $id) => [
                'id' => (int) $id,
                'name' => $group->first()->name,
                'unit' => $group->first()->unit,
                'quantity' => (int) $group->sum('released_quantity'),
            ])->values(),
        ];
    }

    public function distributions(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        return ReliefDistribution::with('household', 'reliefItem')
            ->latest('distributed_at')
            ->limit(100)
            ->get();
    }

    // records a distribution and reduces the stock in one transaction
    public function distribute(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $data = $request->validate([
            'household_id'   => 'required|exists:households,id',
            'relief_item_id' => 'required|exists:relief_items,id',
            'quantity'       => 'required|integer|min:1',
        ]);

        $record = DB::transaction(function () use ($data) {
            $household = Household::findOrFail($data['household_id']);
            $item = ReliefItem::lockForUpdate()->findOrFail($data['relief_item_id']);
            $batches = $item->stockBatches()->get();
            $today = today(self::TIMEZONE)->toDateString();
            $eligibleBatches = $batches->where('expires_on', '>=', $today);
            $expiredQuantity = $batches->sum('quantity_remaining') - $eligibleBatches->sum('quantity_remaining');
            $available = $item->quantity_in_stock - $expiredQuantity;

            if ($available < $data['quantity']) {
                throw ValidationException::withMessages([
                    'quantity' => $expiredQuantity > 0
                        ? "Only {$available} {$item->unit} available for distribution. Expired stock is excluded."
                        : "Only {$available} {$item->unit} left in stock.",
                ]);
            }

            // Release dated batches first. Any remaining quantity comes from undated stock.
            $remaining = $data['quantity'];
            foreach ($eligibleBatches as $batch) {
                $released = min($remaining, $batch->quantity_remaining);
                $batch->decrement('quantity_remaining', $released);
                $remaining -= $released;
                if ($remaining === 0) {
                    break;
                }
            }

            $item->decrement('quantity_in_stock', $data['quantity']);

            return ReliefDistribution::create($data + [
                'distributed_at' => now(),
                'purok' => $household->purok,
            ]);
        });

        return response()->json($record->load('household', 'reliefItem.stockBatches'), 201);
    }
}
