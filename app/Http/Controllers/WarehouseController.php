<?php

namespace App\Http\Controllers;

use App\Http\Requests\Product\ProductListRequest;
use App\Http\Requests\SetActiveRequest;
use App\Http\Requests\Warehouse\StoreWarehouseRequest;
use App\Models\Warehouse;
use App\Services\ProductService;
use App\Services\WarehouseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WarehouseController extends Controller
{
    public function __construct(
        protected WarehouseService $warehouseService
    ) {}

    public function index(Request $request)
    {
        $list = $this->warehouseService->list(
            $request->input('page', 1),
            $request->input('perPage', 10),
            $request->input('search', null),
            $request->boolean('duplicates')
        );

        return Inertia::render('warehouses', [
            'warehouses' => $list['data'],
            'total' => $list['total'],
            'page' => $list['page'],
            'perPage' => $list['perPage'],
            'search' => $request->input('search', null),
            'duplicates' => $request->boolean('duplicates'),
        ]);
    }

    /**
     * Kodi takrorlanadigan skladlar ro'yxati (CSV) — 1С tomoniga berish uchun.
     */
    public function exportRepeatedCodes(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Код', 'УИД', 'Название'], ';');

            foreach ($this->warehouseService->repeatedCodeWarehouses() as $warehouse) {
                fputcsv($output, [$warehouse->code, $warehouse->uid, $warehouse->title], ';');
            }

            fclose($output);
        }, 'sklady-povtoryayushchiesya-kody.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function search(Request $request): JsonResponse
    {
        $search = (string) $request->input('search', '');
        $limit = min((int) $request->input('limit', 20), 50);
        $page = max(0, (int) $request->input('page', 0));

        $warehouses = $this->warehouseService->search($search, $limit, $page);

        return response()->json($warehouses->map(fn (Warehouse $warehouse) => [
            'id' => $warehouse->id,
            'code' => $warehouse->code,
            'title' => $warehouse->title,
        ]));
    }

    public function refresh(): JsonResponse
    {
        set_time_limit(300);

        try {
            $count = $this->warehouseService->syncWarehouses();

            return response()->json([
                'success' => true,
                'count' => $count,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Warehouse $warehouse)
    {
        $warehouse->load('type_info');

        return Inertia::render('warehouses/show', [
            'warehouse' => $warehouse,
        ]);
    }

    public function products(Warehouse $warehouse, ProductListRequest $request, ProductService $productService): JsonResponse
    {
        try {
            // Sklad ОС (asosiy vositalar) qoldig'i — goodsget_stock_leftover_os?whCode
            $products = $productService->getWarehouseOsList(
                warehouse: $warehouse,
                date: $request->input('date')
            );

            return response()->json([
                'success' => true,
                'data' => $products,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function create()
    {
        $warehouse_types = $this->warehouseService->getWarehouseTypes();

        return Inertia::render('warehouses/create', [
            'warehouse_types' => $warehouse_types,
        ]);
    }

    public function store(StoreWarehouseRequest $request)
    {
        $data = $request->validated();

        $this->warehouseService->create($data);

        return redirect()
            ->route('warehouses.index')
            ->with('success', 'Склад успешно создан');
    }

    public function setActive(SetActiveRequest $request, Warehouse $warehouse): RedirectResponse
    {
        $warehouse->update(['is_active' => $request->boolean('is_active')]);

        return back();
    }
}
