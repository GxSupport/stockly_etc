<?php

use App\Models\DepList;
use App\Models\DocumentPriority;
use App\Models\DocumentPriorityConfig;
use App\Models\Documents;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\UserRoles;
use App\Models\Warehouse;
use App\Models\WarehouseType;
use App\Services\DashboardService;
use App\Services\DocumentPriorityService;
use App\Services\DocumentService;

/**
 * IT priyomka mayda tuzatishlari (issue #50, #51, #52): faollikni o'chirib-yoqish,
 * akt turi «Используется», holatlar yig'indisi, tugallangan akt tarixida buxgalter.
 */
beforeEach(function () {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.database' => 'stockly',
    ]);

    cleanupMinorFixesFixtures();
});

afterEach(function () {
    cleanupMinorFixesFixtures();
});

const MINOR_PHONES = [
    'admin' => 998900000501,
    'frp' => 998900000502,
    'boss' => 998900000503,
    'buxgalter' => 998900000504,
];

function cleanupMinorFixesFixtures(): void
{
    $type = DocumentType::where('code', 'TST-MIN')->first();
    if ($type) {
        $documentIds = Documents::where('type', $type->id)->pluck('id');
        DocumentPriority::whereIn('document_id', $documentIds)->delete();
        Documents::whereIn('id', $documentIds)->delete();
        DocumentPriorityConfig::where('type_id', $type->id)->delete();
        $type->delete();
    }

    User::whereIn('phone', array_values(MINOR_PHONES))->delete();
    DepList::where('dep_code', 'TST-MIN')->delete();
    Warehouse::whereIn('code', ['TST-MIN', 'TST-MIN-DUP', 'TST-MIN-ONE'])->delete();
    WarehouseType::where('title', 'TST-MIN')->delete();
}

/**
 * @return array{type: DocumentType, users: array<string, User>}
 */
function createMinorFixesFixtures(): array
{
    $roles = ['admin' => 'admin', 'frp' => 'frp', 'boss' => 'header_frp', 'buxgalter' => 'buxgalter'];

    $users = [];
    foreach ($roles as $key => $role) {
        UserRoles::firstOrCreate(['title' => $role], ['name' => $role, 'is_active' => 1]);
        $users[$key] = User::create([
            'phone' => MINOR_PHONES[$key],
            'name' => 'Minor '.$key,
            'type' => $role,
            'password' => bcrypt('password'),
        ])->fresh();
    }

    $type = DocumentType::create([
        'code' => 'TST-MIN',
        'title' => 'Тестовый мелкие правки',
        'workflow_type' => DocumentType::WORKFLOW_SEQUENTIAL,
        'requires_deputy_approval' => false,
        'is_active' => true,
    ]);

    foreach ([1 => 'frp', 2 => 'header_frp', 3 => 'buxgalter'] as $ordering => $role) {
        DocumentPriorityConfig::create(['type_id' => $type->id, 'ordering' => $ordering, 'user_role' => $role]);
    }

    return ['type' => $type, 'users' => $users];
}

function makeMinorDocument(array $fx, array $attributes = []): Documents
{
    $author = $fx['users']['frp'];

    return Documents::create(array_merge([
        'user_id' => $author->id,
        'author_id' => $author->id,
        'number' => '2026/'.rand(50000, 59999),
        'type' => $fx['type']->id,
        'date_order' => date('Y-m-d'),
        'status' => 1,
        'is_draft' => 1,
    ], $attributes));
}

// ---------- Faollikni o'chirib-yoqish ----------

test('management can deactivate and activate an employee, and the change is saved', function () {
    $fx = createMinorFixesFixtures();
    $target = $fx['users']['frp'];

    $this->actingAs($fx['users']['admin']);

    $this->patch(route('employees.set-active', $target->id), ['is_active' => false])->assertRedirect();
    expect((int) $target->fresh()->is_active)->toBe(0);

    $this->patch(route('employees.set-active', $target->id), ['is_active' => true])->assertRedirect();
    expect((int) $target->fresh()->is_active)->toBe(1);
});

test('nobody can deactivate their own account', function () {
    $fx = createMinorFixesFixtures();
    $admin = $fx['users']['admin'];

    $this->actingAs($admin);
    $this->patch(route('employees.set-active', $admin->id), ['is_active' => false])
        ->assertSessionHas('error', 'Нельзя изменить статус собственной учётной записи');

    expect((int) $admin->fresh()->is_active)->toBe(1);
});

test('departments, warehouses and warehouse types can be deactivated and activated', function () {
    $fx = createMinorFixesFixtures();
    $department = DepList::create(['dep_code' => 'TST-MIN', 'title' => 'Тест', 'is_active' => 1]);
    $warehouse = Warehouse::create(['code' => 'TST-MIN', 'title' => 'Склад тест', 'is_active' => 1]);
    $warehouseType = WarehouseType::create(['title' => 'TST-MIN', 'is_active' => 1]);

    $this->actingAs($fx['users']['admin']);

    $targets = [
        'departments.set-active' => $department,
        'warehouses.set-active' => $warehouse,
        'warehouse-types.set-active' => $warehouseType,
    ];

    foreach ($targets as $route => $model) {
        $this->patch(route($route, $model->id), ['is_active' => false])->assertRedirect()->assertSessionHasNoErrors();
        expect($model->fresh()->is_active)->toBeFalse();

        $this->patch(route($route, $model->id), ['is_active' => true])->assertRedirect()->assertSessionHasNoErrors();
        expect($model->fresh()->is_active)->toBeTrue();
    }
});

test('an ordinary employee cannot change activity flags', function () {
    $fx = createMinorFixesFixtures();
    $department = DepList::create(['dep_code' => 'TST-MIN', 'title' => 'Тест', 'is_active' => 1]);

    $this->actingAs($fx['users']['frp']);

    $this->patch(route('employees.set-active', $fx['users']['boss']->id), ['is_active' => false])->assertForbidden();
    $this->patch(route('departments.set-active', $department->id), ['is_active' => false])->assertForbidden();

    expect((int) $fx['users']['boss']->fresh()->is_active)->toBe(1);
    expect($department->fresh()->is_active)->toBeTrue();
});

test('an act type can be switched off and on from its edit form', function () {
    $fx = createMinorFixesFixtures();
    $type = $fx['type'];
    $payload = ['code' => $type->code, 'title' => $type->title, 'workflow_type' => 1, 'requires_deputy_approval' => false];

    $this->actingAs($fx['users']['admin']);

    $this->put(route('document-types.update', $type->id), [...$payload, 'is_active' => false])
        ->assertRedirect(route('document-types.index'));
    expect($type->fresh()->is_active)->toBeFalse();
    expect(DocumentType::query()->active()->where('id', $type->id)->exists())->toBeFalse();

    $this->put(route('document-types.update', $type->id), [...$payload, 'is_active' => true])
        ->assertRedirect(route('document-types.index'));
    expect($type->fresh()->is_active)->toBeTrue();
});

// ---------- Bosh sahifa ----------

test('every act falls into exactly one status, so the chart adds up to the total', function () {
    $fx = createMinorFixesFixtures();

    makeMinorDocument($fx);
    makeMinorDocument($fx, ['is_draft' => 0, 'status' => 2]);
    makeMinorDocument($fx, ['is_draft' => 0, 'is_returned' => 1]);
    // Qaytarilgan aktni muallif tahrirlagan: ham qoralama, ham qaytarilgan belgisi turadi
    makeMinorDocument($fx, ['is_draft' => 1, 'is_returned' => 1]);
    makeMinorDocument($fx, ['is_draft' => 0, 'is_finished' => 1, 'status' => 3]);

    $stats = (new DashboardService)->getStatsByRole($fx['users']['frp'])['own_documents'];

    expect($stats)->toBe(['total' => 5, 'draft' => 1, 'sent' => 1, 'returned' => 2, 'finished' => 1]);
    expect($stats['draft'] + $stats['sent'] + $stats['returned'] + $stats['finished'])->toBe($stats['total']);
});

// ---------- Tarix ----------

test('the history of a finished act includes the accountant approval', function () {
    $fx = createMinorFixesFixtures();
    $document = makeMinorDocument($fx);
    (new DocumentPriorityService)->createPriority($document->id, $document->type, 'frp');

    foreach (['frp', 'boss', 'buxgalter'] as $key) {
        $this->actingAs($fx['users'][$key]);
        expect((new DocumentService($document->id))->sendToNext())->toBeTrue();
    }

    $document->refresh();
    expect((int) $document->is_finished)->toBe(1);

    $history = (new DocumentService($document->id))->getHistory()['data'];

    expect(collect($history)->pluck('user_info.type')->all())->toBe(['frp', 'header_frp', 'buxgalter']);
    expect(collect($history)->pluck('is_success')->unique()->all())->toBe([1]);
});

test('the history of an act in progress still shows only the passed stages', function () {
    $fx = createMinorFixesFixtures();
    $document = makeMinorDocument($fx);
    (new DocumentPriorityService)->createPriority($document->id, $document->type, 'frp');

    $this->actingAs($fx['users']['frp']);
    (new DocumentService($document->id))->sendToNext();

    $history = (new DocumentService($document->id))->getHistory()['data'];

    expect(collect($history)->pluck('user_info.type')->all())->toBe(['frp']);
});

test('warehouses with a repeated 1C code are marked, filtered and exported (issue #59)', function () {
    $fx = createMinorFixesFixtures();
    Warehouse::create(['code' => 'TST-MIN-DUP', 'uid' => 'aaaaaaaa-0000-0000-0000-000000000001', 'title' => 'Повтор Самарканд', 'is_active' => 1]);
    Warehouse::create(['code' => 'TST-MIN-DUP', 'uid' => 'aaaaaaaa-0000-0000-0000-000000000002', 'title' => 'Повтор Ургенч', 'is_active' => 1]);
    Warehouse::create(['code' => 'TST-MIN-ONE', 'uid' => 'aaaaaaaa-0000-0000-0000-000000000003', 'title' => 'Одиночный', 'is_active' => 1]);

    $this->actingAs($fx['users']['admin']);

    $this->get('/warehouses?search=TST-MIN-&duplicates=1')
        ->assertInertia(fn ($page) => $page
            ->where('duplicates', true)
            ->has('warehouses', 2)
            ->where('warehouses.0.code_repeats', true));

    $this->get('/warehouses?search=TST-MIN-ONE')
        ->assertInertia(fn ($page) => $page->where('warehouses.0.code_repeats', false));

    $csv = $this->get(route('warehouses.repeated-codes.export'))->assertSuccessful()->streamedContent();
    expect($csv)->toContain('Повтор Самарканд')->toContain('Повтор Ургенч')->not->toContain('Одиночный');

    $this->actingAs($fx['users']['frp'])->get(route('warehouses.repeated-codes.export'))->assertForbidden();
});

test('the browser title falls back to Stockly when the app name is left as Laravel (issue #59)', function () {
    config(['app.name' => 'Laravel']);

    $this->get(route('login'))->assertSee('<title inertia>Stockly</title>', false);
});
