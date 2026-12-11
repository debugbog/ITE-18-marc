<?php

namespace App\Http\Controllers;

use App\Models\ReliefDistribution;
use App\Models\ReliefItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReliefController extends Controller
{
    public function items(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        return ReliefItem::orderBy('name')->get();
    }

    public function storeItem(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $data = $request->validate([
            'name'     => 'required|string|max:100|unique:relief_items,name',
            'unit'     => 'required|string|max:30',
            'quantity' => 'required|integer|min:1|max:1000000',
        ], [
            'name.unique' => 'This item is already in the list. Choose it from the list to add stock.',
        ]);

        $item = ReliefItem::create([
            'name'              => $data['name'],
            'unit'              => $data['unit'],
            'quantity_in_stock' => $data['quantity'],
        ]);

        return response()->json($item, 201);
    }

    public function addStock(Request $request, ReliefItem $reliefItem)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $data = $request->validate([
            'quantity' => 'required|integer|min:1|max:1000000',
        ]);

        $reliefItem->increment('quantity_in_stock', $data['quantity']);

        return $reliefItem->fresh();
    }

    private function buildDistributionQuery(Request $request)
    {
        $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'sort' => 'nullable|in:asc,desc',
        ]);

        $query = ReliefDistribution::with('household', 'reliefItem');

        if ($request->filled('date')) {
            $query->whereDate('distributed_at', $request->input('date'));
        }

        $direction = $request->input('sort', 'desc');
        $query->orderBy('distributed_at', $direction);

        return $query;
    }

    public function distributionDates(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        return ReliefDistribution::selectRaw('DATE(distributed_at) as date')
            ->distinct()
            ->orderBy('date')
            ->pluck('date');
    }

    public function distributions(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        return $this->buildDistributionQuery($request)
            ->limit(200)
            ->get();
    }

    public function exportDistributions(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $records = $this->buildDistributionQuery($request)->get();
        $dateSuffix = $request->filled('date') ? $request->input('date') : now()->format('Y-m-d');
        $filename = "relief-distributions-{$dateSuffix}.csv";

        return response()->streamDownload(function () use ($records) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['ID', 'Household Head', 'Purok', 'Relief Item', 'Quantity', 'Unit', 'Distributed At']);

            foreach ($records as $row) {
                fputcsv($handle, [
                    $row->id,
                    $row->household?->head_name ?? '',
                    $row->household ? "Purok {$row->household->purok}" : '',
                    $row->reliefItem?->name ?? '',
                    $row->quantity,
                    $row->reliefItem?->unit ?? '',
                    $row->distributed_at?->format('Y-m-d H:i:s') ?? '',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function distribute(Request $request)
    {
        abort_unless($request->user()->isStaff(), 403, 'Staff only.');

        $data = $request->validate([
            'household_id'   => 'required|exists:households,id',
            'relief_item_id' => 'required|exists:relief_items,id',
            'quantity'       => 'required|integer|min:1',
        ]);

        $record = DB::transaction(function () use ($data) {
            $item = ReliefItem::lockForUpdate()->findOrFail($data['relief_item_id']);

            if ($item->quantity_in_stock < $data['quantity']) {
                throw ValidationException::withMessages([
                    'quantity' => "Only {$item->quantity_in_stock} {$item->unit} left in stock.",
                ]);
            }

            $item->decrement('quantity_in_stock', $data['quantity']);

            return ReliefDistribution::create($data + ['distributed_at' => now()]);
        });

        return response()->json($record->load('household', 'reliefItem'), 201);
    }
}