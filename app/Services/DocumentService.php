<?php

namespace App\Services;

use App\Data\ProductData;
use App\Data\ProductServiceData;
use App\Http\Integrations\IstTelecom\Requests\GetGoodsRequest;
use App\Http\Integrations\IstTelecom\Warehouse;
use App\Models\DocumentPriority;
use App\Models\DocumentPriorityConfig;
use App\Models\DocumentProducts;
use App\Models\DocumentReturned;
use App\Models\Documents;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\Warehouse as WarehouseModel;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DocumentService
{
    /** Faqat foydalanuvchining o'zi yaratgan hujjatlar */
    public const SCOPE_MINE = 'mine';

    /** Faqat foydalanuvchi tasdig'ini kutayotgan (boshqalardan kelgan) hujjatlar */
    public const SCOPE_INCOMING = 'incoming';

    /** Ikkalasi ham */
    public const SCOPE_ALL = 'all';

    public Documents $document;

    /** @var User|null Joriy foydalanuvchi — qarang __get() */
    // Ataylab e'lon qilinmagan: $this->user har safar __get() orqali Auth::user() dan olinadi.

    public ?DocumentPriority $priority;

    public ?DocumentPriorityConfig $current_config;

    private bool $attachedHead = false;

    /** @var Collection<int, int>|null */
    private ?Collection $incomingIds = null;

    private mixed $requestFront;

    public function __construct(?int $id = null)
    {
        if (! is_null($id)) {
            $document = Documents::find($id);
            if (empty($document)) {
                throw new \Exception('АКТ не найден!');
            } else {
                $this->document = $document;
                $this->setPriority();
            }
        }
    }

    /**
     * Joriy foydalanuvchi har safar Auth dan olinadi. Konstruktorda muhrlab bo'lmaydi:
     * controller'ga inject qilingan servis bir nechta so'rovda qayta ishlatilishi mumkin.
     * (PHP 8.2 bilan mos — property hook ishlatilmaydi.)
     */
    public function __get(string $name): mixed
    {
        if ($name === 'user') {
            return Auth::user();
        }

        throw new \LogicException("Undefined property: DocumentService::\${$name}");
    }

    private function setPriority(): void
    {
        $priorityService = new DocumentPriorityService;

        // Odatiy priority olish (deputy_director endi rol asosida ishlaydi — maxsus holat kerak emas)
        $this->priority = $priorityService->getPriorityByOrdering(
            $this->document->id,
            $this->document->status
        );

        // Agar priority 'assigned' bo'lsa va user_id bilan bog'langan bo'lsa,
        // faqat shu foydalanuvchi uchun priority olish
        if ($this->priority && $this->priority->user_role === 'assigned' && $this->user) {
            $assignedPriority = $priorityService->getPriorityByOrderingAndUser(
                $this->document->id,
                $this->document->status,
                $this->user->id
            );
            // Agar foydalanuvchi uchun maxsus priority topilsa, uni ishlatish
            if ($assignedPriority && $assignedPriority->user_role === 'assigned') {
                $this->priority = $assignedPriority;
            }
        }
    }

    private function setRequest($request): void
    {
        $this->requestFront = $request;
    }

    public function list(Request $request, $status)
    {
        // Get filters and pagination parameters
        $search = $request->input('search');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $documentType = $request->input('document_type');
        $documentStatus = $request->input('is_finished');
        $perPage = $request->input('per_page', 20);

        // For draft and return, the logic is simple and correct.
        if ($status === 'draft') {
            $query = Documents::with(['user_info', 'document_type', 'products', 'priority'])
                ->where('is_draft', 1)
                ->where('user_id', $this->user->id);

            $this->applyFilters($query, $search, $startDate, $endDate, $documentType, $documentStatus);

            return $query->latest()->paginate($perPage);
        }

        if ($status === 'return') {
            $query = Documents::with(['user_info', 'document_type', 'products', 'priority'])
                ->withCount(['notes as unread_returns_count' => fn ($q) => $q
                    ->where('to_id', $this->user->id)
                    ->where('is_solved', 0)])
                ->where('is_returned', 1)
                ->where('user_id', $this->user->id);

            $this->applyFilters($query, $search, $startDate, $endDate, $documentType, $documentStatus);

            return $query->latest()->paginate($perPage);
        }

        if ($status === 'sent') {
            $scope = $this->resolveScope($request->input('scope'));

            $query = Documents::with(['user_info', 'author', 'document_type', 'products', 'priority.role_info'])
                ->where('is_draft', 0)
                ->where('is_returned', 0);

            $awaitingIds = $scope === self::SCOPE_MINE ? collect() : $this->awaitingDocumentIds();

            if ($scope === self::SCOPE_MINE) {
                $query->where('author_id', $this->user->id);
            } elseif ($scope === self::SCOPE_INCOMING) {
                // Faqat hozir aynan shu foydalanuvchining tasdig'ini kutayotganlar (issue #31);
                // o'tib ketganlari «Все» da qoladi
                $query->whereIn('id', $awaitingIds);
            } else {
                $incomingIds = $this->incomingDocumentIds();
                $query->where(function ($q) use ($incomingIds) {
                    $q->where('author_id', $this->user->id)
                        ->orWhereIn('id', $incomingIds);
                });
            }

            // Dashboard'dagi «Члены команды» qatoridan muallif bo'yicha o'tish uchun.
            // Qamrov yuqorida allaqachon cheklangani uchun bu faqat qo'shimcha filtr.
            if ($author = $request->input('author')) {
                $query->where('author_id', $author);
            }

            $this->applyFilters($query, $search, $startDate, $endDate, $documentType, $documentStatus);

            // «Входящие» — oxirgi kelgan (bosqichi o'zgargan) akt tepada
            $paginator = $query->latest($scope === self::SCOPE_INCOMING ? 'updated_at' : 'created_at')->paginate($perPage);

            // Qator ro'yxatda ajralib turishi uchun: hozir aynan shu foydalanuvchining
            // tasdig'ini kutayotgan akt (issue #39). Ochganda emas, faqat tasdiqlash /
            // rad etishdan keyin yo'qoladi — chunki awaitingApprovalFor bosqichga bog'liq.
            $paginator->getCollection()->each(function (Documents $document) use ($awaitingIds) {
                $document->setAttribute('is_awaiting_me', $awaitingIds->contains($document->id));
            });

            return $paginator;
        }

        // 'incoming' - Kelgan hujjatlar (faqat tayinlangan hujjatlar - oddiy ishchilar uchun)
        if ($status === 'incoming') {
            $documentIdsQuery = DocumentPriority::where('is_active', 1)
                ->where('is_success', false)
                ->where('user_role', 'assigned')
                ->where('user_id', $this->user->id)
                ->whereHas('document', function ($query) use ($search, $startDate, $endDate, $documentType, $documentStatus) {
                    $query->where('is_draft', 0)
                        ->where('is_returned', 0)
                        // Qabul qiluvchi aktni faqat o'z bosqichiga yetganda ko'radi
                        // (boshliq tasdiqlagandan keyin). status < ordering bo'lsa ko'rinmaydi.
                        ->whereColumn('documents.status', 'document_priority.ordering');

                    if ($search) {
                        $query->where('number', 'like', "%{$search}%");
                    }

                    if ($startDate) {
                        $query->where('date_order', '>=', $startDate);
                    }

                    if ($endDate) {
                        $query->where('date_order', '<=', $endDate);
                    }

                    if ($documentType) {
                        $query->where('type', $documentType);
                    }

                    if ($documentStatus === 'finished') {
                        $query->where('is_finished', 1);
                    } elseif ($documentStatus === 'processing') {
                        $query->where('is_finished', 0);
                    }
                });

            $documentIds = $documentIdsQuery->pluck('document_id');

            return Documents::with(['user_info', 'document_type', 'products', 'priority.role_info'])
                ->whereIn('id', $documentIds)
                ->latest()
                ->paginate($perPage);
        }

        // Fallback for any other status, though the route is constrained.
        return Documents::query()->where('id', -1)->paginate($perPage);
    }

    /**
     * «Отправленные» ro'yxatida foydalanuvchi uchun mantiqiy bo'lgan qamrovlar (issue #31).
     * - frp: unga hech kim hujjat yubormaydi — faqat «Мои», filtr ko'rsatilmaydi.
     * - Tasdiqlash zanjiridagi rollar (header_frp, deputy_director, director, buxgalter): «Входящие» va «Все»
     *   hujjat yaratgan-yaratmaganidan qat'i nazar doim mavjud.
     * - «Мои» faqat akt yaratadigan rollarda (header_frp, deputy_director).
     *
     * @return array<int, string>
     */
    public function availableScopes(): array
    {
        if ($this->user->type === 'frp' || ! $this->isApproverRole()) {
            return [self::SCOPE_MINE];
        }

        $scopes = [];

        if ($this->user->canCreateDocuments()) {
            $scopes[] = self::SCOPE_MINE;
        }

        $scopes[] = self::SCOPE_INCOMING;
        $scopes[] = self::SCOPE_ALL;

        return $scopes;
    }

    /**
     * So'ralgan qamrovni tekshirish. Ruxsat etilmagan yoki bo'sh qiymat kelsa:
     * tasdiq kutayotgan hujjat bo'lsa — «Входящие» (e'tibordan chetda qolmasin), aks holda «Все».
     */
    public function resolveScope(?string $requested): string
    {
        $available = $this->availableScopes();

        if ($requested && in_array($requested, $available, true)) {
            return $requested;
        }

        if (in_array(self::SCOPE_INCOMING, $available, true) && $this->incomingCount() > 0) {
            return self::SCOPE_INCOMING;
        }

        if (in_array(self::SCOPE_ALL, $available, true)) {
            return self::SCOPE_ALL;
        }

        return $available[0] ?? self::SCOPE_MINE;
    }

    /**
     * Foydalanuvchi roli biror hujjat turining tasdiqlash zanjirida bormi.
     */
    private function isApproverRole(): bool
    {
        return DocumentPriorityConfig::query()->where('user_role', $this->user->type)->exists();
    }

    /**
     * Hozir aynan shu foydalanuvchining tasdig'ini kutayotgan hujjatlar (assigned bosqichisiz).
     *
     * @return Collection<int, int>
     */
    private function awaitingDocumentIds(): Collection
    {
        return DocumentPriority::query()
            ->awaitingApprovalFor($this->user)
            ->where('user_role', '!=', 'assigned')
            ->distinct()
            ->pluck('document_id');
    }

    /**
     * «Входящие» — boshqa xodim yaratgan va tasdiqlash zanjiri foydalanuvchidan o'tadigan hujjatlar.
     *
     * Bu yerda hujjat qaysi bosqichda turgani tekshirilmaydi: boshliq o'zi tasdiqlagan aktni
     * keyin ham shu ro'yxatdan topa olishi kerak. Tasdiq kutayotganlari incomingCount() da
     * alohida sanaladi va «Входящие» yonidagi hisoblagichda ko'rsatiladi.
     *
     * 'assigned' bosqichi bu yerda emas — u alohida «Келган» tabida ko'rsatiladi.
     *
     * @return Collection<int, int>
     */
    private function incomingDocumentIds(): Collection
    {
        return $this->incomingIds ??= DocumentPriority::query()
            ->where('is_active', 1)
            ->where('user_role', $this->user->type)
            ->where(function ($query) {
                $query->whereNull('user_id')->orWhere('user_id', $this->user->id);
            })
            ->whereHas('document', function ($query) {
                // author_id NULL — muallifi aniqlanmagan eski hujjat; u «Мои» ga tushmagani uchun
                // bu yerdan ham chiqarib yuborilsa, ro'yxatdan butunlay yo'qoladi.
                $query->whereNull('author_id')
                    ->orWhere('author_id', '!=', $this->user->id);
            })
            ->pluck('document_id');
    }

    /**
     * Hozir aynan shu foydalanuvchining tasdig'ini kutayotgan hujjatlar soni.
     */
    public function incomingCount(): int
    {
        return $this->awaitingDocumentIds()->count();
    }

    private function applyFilters($query, $search, $startDate, $endDate, $documentType, $documentStatus): void
    {
        if ($search) {
            $query->where('number', 'like', "%{$search}%");
        }

        if ($startDate) {
            $query->whereDate('date_order', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('date_order', '<=', $endDate);
        }

        if ($documentType) {
            $query->where('document_type_id', $documentType);
        }

        if ($documentStatus) {
            $query->where('is_finished', $documentStatus);
        }
    }

    public function create(Request $request): JsonResponse
    {
        DB::beginTransaction();
        try {
            $document = new Documents;
            $document->type = $request->input('type');
            // Проверяем что тип документа указан
            if (is_null($document->type)) {
                throw new \Exception('Тип документа обязателен для заполнения');
            }
            $document->user_id = $this->user->id;
            $document->author_id = $this->user->id;
            $document->date_order = date('Y-m-d');
            $document->number = $request->input('number');
            $document->main_tool = $request->input('main_tool');
            $document->subscriber_title = $request->input('subscriber_title');
            $document->address = $request->input('address');
            $document->in_charge = $request->input('in_charge');
            $document->assigned_user_id = $request->input('assigned_user_id');
            $document->requires_deputy_approval = $this->resolveRequiresDeputyApproval($request);
            $document->is_draft = 1;
            $document->status = 1;
            $document->save();

            $total_amount = 0;
            foreach ($request->input('products', []) as $product) {
                $this->addProduct($product, $document->id);
                $total_amount += $product['amount'];
            }
            $document->total_amount = $total_amount;
            $document->save();
            $this->document = $document;

            // Проверяем приоритеты только для обычных документов (не возвращенных)
            // To'g'ridan-to'g'ri workflow uchun config tekshiruvini o'tkazib yuborish
            $documentType = DocumentType::find($document->type);
            if (! $document->is_returned && (! $documentType || ! $documentType->isDirectWorkflow())) {
                $this->checkStartPriorityConfig();
                $this->checkStartPriority();
            }

            $this->createPriority();
            DB::commit();

            return response()->json(['success' => true, 'data' => ['id' => $document->id]], 201);
        } catch (QueryException $e) {
            DB::rollback();
            Log::error('DocumentService::create QueryException: '.$e->getMessage(), [
                'user_id' => $this->user->id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['success' => false, 'message' => 'Ошибка базы данных: '.$e->getMessage()], 503);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('DocumentService::create Exception: '.$e->getMessage(), [
                'user_id' => $this->user->id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * @throws \Exception
     */
    public function update(Request $request, int $id): JsonResponse
    {
        // Birinchi tekshiruvlar - transaction dan tashqarida
        $document = Documents::find($id);
        if (! $document) {
            throw new \Exception('АКТ не найден!');
        }

        // Faqat qoralama yoki qaytarilgan aktni tahrirlash mumkin. Status bo'yicha tekshirib bo'lmaydi:
        // header_frp / deputy_director qoralamasi o'z bosqichidan (2 / 3) boshlanadi (issue #29, #30).
        if (! $document->is_draft && ! $document->is_returned) {
            throw new \Exception('АКТ изменить невозможно!');
        }

        // Дополнительная проверка на завершенность документа
        if ($document->is_finished) {
            throw new \Exception('Завершенный документ нельзя изменить!');
        }

        if ((int) ($document->author_id ?? $document->user_id) !== (int) $this->user->id) {
            throw new \Exception('Изменить АКТ может только его автор');
        }

        $this->document = $document;

        DB::beginTransaction();
        try {
            $this->removeProduct($id);

            $document->type = $request->input('document_type_id');
            // Проверяем что тип документа указан
            if (is_null($document->type)) {
                throw new \Exception('Тип документа обязателен для заполнения');
            }
            $document->user_id = $this->user->id;
            $document->author_id ??= $this->user->id;
            // Для существующих документов дата не изменяется
            $document->number = $request->input('number');
            $document->main_tool = $request->input('main_tool');
            $document->subscriber_title = $request->input('subscriber_title');
            $document->address = $request->input('address');
            $document->in_charge = $request->input('in_charge');
            $document->assigned_user_id = $request->input('assigned_user_id');
            $document->requires_deputy_approval = $this->resolveRequiresDeputyApproval($request);
            $document->note = $request->input('note');
            $document->is_draft = 1;
            $document->status = 1;
            $document->save();

            $total_amount = 0;
            foreach ($request->input('products', []) as $product) {
                $this->addProduct($product, $document->id);
                $total_amount += $product['amount'];
            }
            $document->total_amount = $total_amount;
            $document->save();
            $this->document = $document;

            // To'g'ridan-to'g'ri workflow uchun config tekshiruvini o'tkazib yuborish
            $documentType = DocumentType::find($document->type);
            if (! $documentType || ! $documentType->isDirectWorkflow()) {
                // Проверяем приоритеты только для обычных документов (не возвращенных)
                $this->checkStartPriorityConfig();
            }
            // $this->checkStartPriority();

            $this->removePriority();
            $this->createPriority();
            DB::commit();

            return response()->json(['success' => true, 'data' => ['id' => $document->id]], 200);
        } catch (QueryException $e) {
            DB::rollback();
            Log::error('DocumentService::update QueryException: '.$e->getMessage(), [
                'id' => $id,
                'user_id' => $this->user->id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['success' => false, 'message' => 'Ошибка базы данных: '.$e->getMessage()], 503);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('DocumentService::update Exception: '.$e->getMessage(), [
                'id' => $id,
                'user_id' => $this->user->id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function removePriority(): void
    {
        (new DocumentPriorityService)->removePriority($this->document->id);
    }

    private function addProduct($data, $document_id): void
    {
        $product = new DocumentProducts;
        $product->document_id = $document_id;
        $product->user_id = $data['user_id'] ?? $this->user->id;

        // Frontenddan to'g'ridan-to'g'ri kelgan maydonlarni ishlatish
        // selected_product null bo'lishi mumkin (masalan, composition interface uchun)
        if (isset($data['selected_product']) && is_array($data['selected_product'])) {
            $product->title = $data['selected_product']['name'] ?? $data['product_name'] ?? '';
            $product->measure = $data['selected_product']['measure'] ?? $data['measure'] ?? '';
            $product->nomenclature = $data['selected_product']['nomenclature'] ?? $data['nomenclature'] ?? '';
            $product->product_code = $data['selected_product']['code'] ?? $data['product_code'] ?? null;
        } else {
            // selected_product bo'lmaganda to'g'ridan-to'g'ri maydonlardan olish
            $product->title = $data['product_name'] ?? '';
            $product->measure = $data['measure'] ?? '';
            $product->nomenclature = $data['nomenclature'] ?? '';
            $product->product_code = $data['product_code'] ?? null;
        }

        // amount — klient yuborgan qator summasi (narx × miqdor)
        $product->amount = $data['amount'] ?? 0;
        $product->warehouse_code = $data['warehouse_code'] ?? null;
        $product->warehouse_name = $data['warehouse_name'] ?? null;
        $product->quantity = $data['quantity'] ?? 1;
        $product->note = $data['note'] ?? '';

        try {
            $product->save();
        } catch (QueryException $e) {
            throw new \Exception($e->getMessage());
        }
    }

    private function removeProduct($document_id): void
    {
        try {
            DocumentProducts::query()->where('document_id', $document_id)
                ->delete();
        } catch (QueryException $e) {
            throw new \Exception($e->getMessage());
        }
    }

    /**
     * Yaratuvchi o'zi deputy_director bo'lsa, uning bosqichi belgidan qat'i nazar zanjirda qoladi (issue #30) —
     * aks holda o'z bosqichi tushib, hujjat noto'g'ri bosqichga ishora qilib qolardi.
     */
    private function resolveRequiresDeputyApproval(Request $request): bool
    {
        if ($this->user->type === 'deputy_director') {
            return true;
        }

        return (bool) $request->input('requires_deputy_approval', false);
    }

    /**
     * Yaratuvchi roli hujjat turining tasdiqlash zanjirida bo'lishi shart —
     * zanjir aynan shu bosqichdan boshlanadi (frp, header_frp, deputy_director; issue #29, #30).
     */
    public function checkStartPriorityConfig(): void
    {
        $inChain = $this->user->canCreateDocuments() && DocumentPriorityConfig::query()
            ->where('type_id', $this->document->type)
            ->where('user_role', $this->user->type)
            ->exists();

        if (! $inChain) {
            throw new \Exception('Вы не можете перевести заявку на следующий этап');
        }
    }

    public function checkStartPriority()
    {
        Log::error('DocumentService::checkStartPriority - Checking start priority', [
            'document_id' => $this->document->id,
        ]);
        $check = (new DocumentPriorityService)->getPriorityByOrdering($this->document->id, 2);
        if ($check) {
            throw new \Exception('Приложение не находится в статусе startProcess!');
        }
    }

    public function createPriority()
    {
        // Убеждаемся что document и type установлены
        if (! $this->document || is_null($this->document->type)) {
            Log::error('DocumentService::createPriority - document or type is null', [
                'document' => $this->document ? $this->document->id : 'null',
                'type' => $this->document ? $this->document->type : 'null',
            ]);
            throw new \Exception('Документ или тип документа не установлен');
        }

        $priorityService = new DocumentPriorityService;
        $priorityService->createPriority(
            $this->document->id,
            $this->document->type,
            $this->user->type
        );

        // Hujjat yaratuvchining o'z bosqichidan boshlanadi: frp → 1, header_frp → 2, deputy_director → 3.
        // Undan quyidagi bosqichlar zanjirda yo'q (issue #29, #30).
        $documentType = DocumentType::find($this->document->type);
        if ($documentType && ! $documentType->isDirectWorkflow()) {
            $this->document->status = $priorityService->firstOrdering($this->document->id);
            $this->document->save();
        }
    }

    public function getProductsFromApi($info)
    {

        $date = ($info['date']) ?? date('d.m.Y');
        $date = date('d.m.Y', strtotime($date));
        $foo_code = ($info['foo_code']) ?? null;
        $warehouse_code = ($info['warehouse_code']) ?? null;
        $dep_code = ($info['dep_code']) ?? null;
        $re = new GetGoodsRequest(date: $date, foo_code: $foo_code, dep_code: $dep_code, warehouse_code: $warehouse_code);
        $res = new Warehouse;
        $response = $res->send($re);
        $send = [];
        if ($response->successful()) {
            $clean = str_replace('﻿', '', $response->body());
            $items = json_decode($clean, true);
            foreach ($items as $value) {
                $send[] = new ProductServiceData(
                    $value['ОсновноеСредство'],
                    $this->numberFromStringForProduct($value['СтоимостьОстаток']),
                    $value['КоличествоОстаток'],
                    $this->numberFromStringForProduct($value['АмортизацияОстаток']),
                    $value['ПереоценкаОстаток'],
                    $value['ПодразделениеОрганизации'],
                    $value['СчетУчетаБУ'],
                    $value['СчетНачисленияАмортизацииБУ'],
                    $value['ОсновноеСредствоКод'],
                    $value['СкладКод'],
                    $value['МОЛКод'],
                    $value['ПодразделениеОрганизацииКод'],
                    $value['Склад'] ?? null,
                );
            }
        } else {
            $status = $response->status();
            throw new \ErrorException('Ошибка подключения к серверу,ошибка: '.$status);
        }

        return $send;

    }

    /**
     * Sklad qoldig'i — ProductService::getProductsList (1C get_stock_wh, issue #24) bilan bitta manba.
     *
     * @return array<int, ProductData>
     *
     * @throws \ErrorException
     */
    public function getGoods(WarehouseModel $warehouse, ?string $date = null): array
    {
        try {
            return app(ProductService::class)->getProductsList($warehouse, $date);
        } catch (\Exception $e) {
            throw new \ErrorException($e->getMessage());
        }
    }

    // Workflow methods from old DocumentService
    public function runProcess($request): JsonResponse
    {
        DB::beginTransaction();
        $this->setRequest($request);
        $this->checkAcceptUser();
        if ($this->document->status == 1) {
            $this->unCheckIsReturned();
        }
        $this->checkAcceptStep();
        $this->checkOptions();
        $this->process();
        DB::commit();

        return response()->json(['success' => true]);
    }

    private function process()
    {
        $this->priority->is_success = true;
        $this->priority->user_id = $this->user->id;
        $this->savePriority();

        $priorityService = new DocumentPriorityService;
        $shouldNotify = false;
        $nextOrdering = $this->priority->ordering + 1;

        // deputy_director uchun - barcha deputy_directorlar tasdiqlagunga qadar statusni o'zgartirmaslik
        if ($this->priority->user_role === 'deputy_director') {
            // Barcha deputy_directorlar tasdiqlagan bo'lsa, keyingi bosqichga o'tish
            if ($priorityService->allDeputyDirectorsApproved($this->document->id, $this->priority->ordering)) {
                if ($this->lastPriority()) {
                    $this->document->is_finished = 1;
                } else {
                    $shouldNotify = true;
                }
                $this->document->status = $nextOrdering;
                $this->document->user_id = null;
            }
            // Aks holda status o'zgarmaydi, keyingi deputy_director tasdiqlashini kutadi
        } else {
            // Boshqa rollar uchun odatiy logika
            if ($this->lastPriority()) {
                $this->document->is_finished = 1;
            } else {
                $shouldNotify = true;
            }
            $this->document->status = $nextOrdering;
            $this->document->user_id = $this->attachedHead && isset($this->user->senior_id) ? $this->user->senior_id : null;
        }

        if ($this->priority->ordering == 1) {
            $this->document->is_draft = 0;
            $second = $priorityService->getPriorityByOrdering($this->document->id, 2);
            if ($this->attachedHead && isset($this->user->senior_id) && $second) {
                $priorityService->updateDocumentPriority($second->id, ['user_id' => $this->user->senior_id]);
            }
        }
        $this->saveDocument();

        // Keyingi odamga Telegram orqali xabar yuborish
        if ($shouldNotify) {
            (new TelegramService)->notifyNextApprover($this->document, $nextOrdering);
        }
    }

    public function lastPriority(): bool
    {
        return (new DocumentPriorityService)->lastDocumentPriority(
            $this->document->id,
            $this->document->status
        );
    }

    private function savePriority(): void
    {
        $this->priority->save();
    }

    private function saveDocument(): void
    {
        $this->document->save();
    }

    public function checkAcceptUser(): void
    {
        if (! is_null($this->document->user_id) && $this->document->user_id != $this->user->id) {
            throw new \Exception('У вас нет доступа к этом заявки!');
        }
    }

    public function checkAcceptStep(): void
    {
        $this->current_config = $this->checkUserCondition();
        if (is_null($this->current_config)) {
            throw new \Exception('Вы не можете перевести заявку на следующий этап');
        }
    }

    public function checkUserCondition()
    {
        $this->checkDocumentFinished();

        // 'assigned' rol uchun - priority jadvalidan tekshirish
        if ($this->priority->user_role === 'assigned') {
            if ($this->priority->user_id === $this->user->id) {
                // Tayinlangan xodim uchun config qaytarish
                return (object) [
                    'ordering' => $this->priority->ordering,
                    'user_role' => 'assigned',
                    'options' => json_encode(['sms_confirm' => true]),
                ];
            }

            return null;
        }

        // 'deputy_director' rol uchun - priority jadvalidan tekshirish
        if ($this->priority->user_role === 'deputy_director') {
            if ($this->priority->user_id === $this->user->id && ! $this->priority->is_success) {
                // deputy_director uchun config qaytarish
                return (object) [
                    'ordering' => $this->priority->ordering,
                    'user_role' => 'deputy_director',
                    'options' => json_encode(['sms_confirm' => true]),
                ];
            }

            return null;
        }

        return (new DocumentPriorityService)
            ->checkConfigByOrderingRole($this->priority->ordering, $this->user->type, $this->document->type);
    }

    public function checkDocumentFinished(): void
    {
        if ($this->document->is_finished == 1) {
            throw new \Exception('Заявка завершена!');
        }
    }

    public function checkOptions(): void
    {
        $options = json_decode($this->current_config->options, true);
        if (! is_null($options)) {
            foreach ($options as $key => $option) {
                if ($key == 'attached_head' && $option === true) {
                    $this->checkAttachedHead();
                }
                if ($key == 'sms_confirm' && $option === true) {
                    $this->checkSmsConfirm();
                }
                if ($key == 'check_product' && $option === true) {
                    $this->checkProduct();
                }
                if ($key == 'check_main' && $option === true) {
                    $this->checkMainTools();
                }
            }
        }
    }

    public function checkAttachedHead(): void
    {
        $this->attachedHead = true;
    }

    public function checkSmsConfirm(): void
    {
        if (! $this->requestFront->input('code') || ! $this->requestFront->input('token')) {
            throw new \Exception('На этом шаге подтверждение по смс обязательно!');
        }
    }

    public function checkProduct(): void
    {
        // Product validation logic would go here
    }

    public function checkMainTools(): void
    {
        // Main tools validation logic would go here
    }

    public function unCheckIsReturned(): void
    {
        $this->document->is_returned = 0;
        $this->document->save();
    }

    /**
     * Joriy foydalanuvchi aktni keyingi bosqichga o'tkaza oladimi.
     * Qoralama yoki qaytarilgan aktni faqat muallif yuboradi; yuborilgan aktni —
     * faqat hozir shu bosqichda tasdig'i kutilayotgan foydalanuvchi.
     *
     * @throws \Exception
     */
    public function ensureCanApprove(): void
    {
        if ($this->document->is_finished) {
            throw new \Exception('Документ уже завершен');
        }

        if ($this->document->is_draft || $this->document->is_returned) {
            $ownerId = $this->document->author_id ?? $this->document->user_id;
            if ((int) $ownerId !== (int) $this->user->id) {
                throw new \Exception('Отправить АКТ может только его автор');
            }

            return;
        }

        if (! $this->isAwaitingCurrentUser()) {
            throw new \Exception('Вы не можете перевести заявку на следующий этап');
        }
    }

    /**
     * Joriy foydalanuvchi aktni rad eta oladimi — faqat hozir tasdig'i kutilayotgan foydalanuvchi.
     *
     * @throws \Exception
     */
    public function ensureCanReject(): void
    {
        if ($this->document->is_finished) {
            throw new \Exception('Документ уже завершен');
        }

        if (! $this->isAwaitingCurrentUser()) {
            throw new \Exception('Вы не можете отказаться от этого АКТ!');
        }
    }

    /**
     * Joriy foydalanuvchi aktni ko'ra oladimi: muallif, tasdiqlash zanjiri ishtirokchisi
     * (roli yoki shaxsan tayinlangani bo'yicha) yoki boshqaruv roli.
     */
    public function canView(): bool
    {
        if ($this->isOwnedByCurrentUser() || in_array($this->user->type, ['admin', 'director', 'buxgalter'], true)) {
            return true;
        }

        // Zanjirning birinchi bosqichi muallifniki: u rol bo'yicha mos kelgan boshqa xodimga ochilmaydi
        $authorOrdering = DocumentPriority::query()->where('document_id', $this->document->id)->min('ordering');

        return DocumentPriority::query()
            ->where('document_id', $this->document->id)
            ->where(function ($query) use ($authorOrdering) {
                $query->where('user_id', $this->user->id)
                    ->orWhere(function ($query) use ($authorOrdering) {
                        $query->whereNull('user_id')
                            ->where('user_role', $this->user->type)
                            ->where('ordering', '>', $authorOrdering);
                    });
            })
            ->exists();
    }

    /**
     * Aktni faqat muallifi tahrirlaydi.
     */
    public function isOwnedByCurrentUser(): bool
    {
        return (int) ($this->document->author_id ?? $this->document->user_id) === (int) $this->user->id;
    }

    private function isAwaitingCurrentUser(): bool
    {
        return DocumentPriority::query()
            ->awaitingApprovalFor($this->user)
            ->where('document_id', $this->document->id)
            ->exists();
    }

    public function sendToNext(): bool
    {
        try {
            DB::beginTransaction();

            // Check if document is already finished
            if ($this->document->is_finished) {
                throw new \Exception('Документ уже завершен');
            }

            // Update priority if exists
            if ($this->priority) {
                $this->priority->is_success = true;
                $this->priority->user_id = $this->user->id;
                $this->priority->save();
            }

            // Check if this is the last priority (e.g., director)
            if ($this->lastPriority()) {
                // Bu oxirgi bosqich - hujjatni yakunlash
                $this->document->is_finished = 1;
                $this->document->is_draft = 0;
                $this->document->save();
            } else {
                // Keyingi bosqichga o'tkazish
                $nextOrdering = $this->document->status + 1;
                $this->document->status = $nextOrdering;
                $this->document->is_draft = 0;
                // Qaytarilgan akt qayta yuborilganda «Возврат» dan chiqadi va qaytarish yozuvlari hal qilingan bo'ladi (issue #32)
                if ($this->document->is_returned) {
                    $this->document->is_returned = 0;
                    DocumentReturned::query()->where('document_id', $this->document->id)->update(['is_solved' => 1]);
                }
                $this->document->save();

                // Keyingi odamga Telegram orqali xabar yuborish
                (new TelegramService)->notifyNextApprover($this->document, $nextOrdering);
            }

            DB::commit();

            return true;
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error sending document to next level: '.$e->getMessage());
            throw $e;
        }
    }

    public function getHistory(): array
    {
        try {
            // Tugallangan aktda oxirgi bosqich (buxgalter) ham tasdiqlangan — u ham tarixga kiradi
            $currentOrdering = $this->document->is_finished ? PHP_INT_MAX : ($this->priority->ordering ?? 5);

            $history = DocumentPriority::query()->where('document_id', $this->document->id)
                ->with('user_info')
                ->where(function ($query) use ($currentOrdering) {
                    $query->where(function ($query1) use ($currentOrdering) {
                        $query1->where('is_active', true)
                            ->where('ordering', '<', $currentOrdering);
                    })->orWhere(function ($query) {
                        $query->where('is_active', false);
                    });
                })
                ->orderBy('created_at', 'asc')
                ->get()
                ->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'user_info' => [
                            'id' => $item->user_info->id ?? null,
                            'name' => $item->user_info->name ?? 'Unknown',
                            'type' => $item->user_info->type ?? 'unknown',
                        ],
                        'is_success' => $item->is_success ?? 1,
                        'created_at' => $item->created_at->toISOString(),
                        'return_info' => $item->return_info ?? [],
                    ];
                })
                ->toArray();

            return ['data' => $history];
        } catch (\Exception $e) {
            Log::error('Error getting document history: '.$e->getMessage());

            return ['data' => []];
        }
    }

    public function getStaffList(): array
    {
        try {
            // Get staff list - you may need to adjust this based on your User model structure
            $director = User::where('type', 'director')->first();

            return [
                'data' => [
                    'director' => [
                        'name' => $director->name ?? 'Не найден',
                    ],
                ],
            ];
        } catch (\Exception $e) {
            Log::error('Error getting staff list: '.$e->getMessage());

            return ['data' => []];
        }
    }

    public function rejectDocument(string $note): bool
    {
        DB::beginTransaction();
        try {
            $this->checkAddNote();
            $document_id = $this->document->id;
            $from_id = $this->user->id;
            $to_id = $this->getToCharge();
            $returned_priority = $this->priority->id;

            $this->saveDocumentReturned(
                $document_id,
                $from_id,
                $to_id,
                $note,
                $returned_priority
            );

            $this->document->is_returned = 1;
            $this->document->status = $this->getReturnedStatus();
            $this->document->user_id = $to_id;
            $this->document->save();

            $this->deActiveDocumentPriority();

            DB::commit();

            // Hujjat egasiga Telegram orqali qaytarilganlik haqida xabar yuborish
            $toUser = User::find($to_id);
            if ($toUser) {
                (new TelegramService)->notifyDocumentReturned($this->document, $toUser, $note);
            }

            return true;
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error rejecting document: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Check if user can reject this document
     */
    public function checkAddNote(): void
    {
        $message = 'Вы не можете отказаться от этого АКТ!';
        Log::info('Checking reject permissions', [
            'priority_user_role' => $this->priority->user_role ?? 'null',
            'current_user_type' => $this->user->type,
            'document_user_id' => $this->document->user_id ?? 'null',
            'current_user_id' => $this->user->id,
        ]);

        // deputy_director endi rol asosida ishlaydi — rol bo'yicha tekshiriladi
        if ($this->priority->user_role != $this->user->type) {
            throw new \Exception($message);
        }
        if (! is_null($this->document->user_id)) {
            //            if ($this->document->user_id != $this->user->id) {
            //                throw new \Exception($message);
            //            }
        }
    }

    /**
     * Get the user ID to assign document to after rejection
     */
    /**
     * Rad etilgan hujjat kimga qaytadi — har doim hujjat muallifiga.
     * Zanjirning 1-bosqichi header_frp / deputy_director yaratgan hujjatda umuman yo'q (issue #29, #30, #32).
     */
    public function getToCharge(): int
    {
        if ($this->document->author_id) {
            return (int) $this->document->author_id;
        }

        $first_priority = (new DocumentPriorityService)->getPriorityByOrdering(
            $this->document->id,
            (new DocumentPriorityService)->firstOrdering($this->document->id)
        );

        return (int) ($first_priority?->user_id ?? $this->document->user_id);
    }

    /**
     * Get status to set when document is returned
     */
    public function getReturnedStatus(): int
    {
        return 1;
    }

    /**
     * Foydalanuvchiga qaytarilgan va u hali ochib ko'rmagan aktlar soni (issue #32).
     * «Возврат» tabi yonidagi raqam va layout'dagi ogohlantirish shundan.
     */
    public static function unreadReturnedCount(User $user): int
    {
        return DocumentReturned::query()
            ->where('to_id', $user->id)
            ->where('is_solved', 0)
            ->whereHas('document', fn ($q) => $q->where('is_returned', 1))
            ->distinct('document_id')
            ->count('document_id');
    }

    /**
     * Joriy foydalanuvchi qaytarilgan aktni ochdi — qaytarish yozuvlari «o'qilgan» (is_solved) bo'ladi.
     */
    public function markReturnedAsRead(): void
    {
        if (! $this->document->is_returned) {
            return;
        }

        DocumentReturned::query()
            ->where('document_id', $this->document->id)
            ->where('to_id', $this->user->id)
            ->where('is_solved', 0)
            ->update(['is_solved' => 1]);
    }

    /**
     * Save document returned record
     */
    public function saveDocumentReturned(
        int $document_id,
        int $from_id,
        int $to_id,
        string $note,
        int $priority_id
    ): void {
        $returned = new DocumentReturned;
        $returned->document_id = $document_id;
        $returned->from_id = $from_id;
        $returned->to_id = $to_id;
        $returned->note = $note;
        $returned->priority_id = $priority_id;
        try {
            $returned->save();
        } catch (QueryException $e) {
            throw new \Exception('Error saving returned document: '.$e->getMessage());
        }
    }

    /**
     * Deactivate document priorities after rejection
     */
    public function deActiveDocumentPriority(): void
    {
        DocumentPriority::where('document_id', $this->document->id)
            ->where('ordering', '>', $this->priority->ordering)
            ->delete();

        DocumentPriority::where('document_id', $this->document->id)
            ->where('ordering', $this->priority->ordering)
            ->update(['user_id' => $this->user->id]);

        DocumentPriority::where('document_id', $this->document->id)
            ->update(['is_active' => 0]);
    }

    /**
     * Get document owner for notifications
     */
    public function getDocumentOwner(): User
    {
        return User::where('id', $this->document->user_id)->first();
    }

    /**
     * Generate rejection message for notifications
     */
    public function returnMessage($note): string
    {
        return '*№ документа:* '.$this->document->number."
*Тип:* Отказать ❌
*Причина:* $note";
    }

    public function numberFromStringForProduct(?string $number): float
    {
        // если значение пустое или null
        if (empty($number)) {
            return 0.0;
        }

        // убираем запятые и пробелы
        $number = str_replace([',', ' '], '', $number);

        // проверяем что значение числовое
        if (! is_numeric($number)) {
            return 0.0;
        }

        // конвертируем сумму в сумы в тийины
        $number = (float) $number * 100;
        // форматируем число в float
        $number = $number / 100;

        return $number;
    }
}
