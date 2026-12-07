<?php

use App\Http\Integrations\IstTelecom\Requests\SendSmsRequest;
use App\Models\DepList;
use App\Models\DocumentPriority;
use App\Models\DocumentPriorityConfig;
use App\Models\DocumentReturned;
use App\Models\Documents;
use App\Models\DocumentType;
use App\Models\LogSms;
use App\Models\User;
use App\Models\UserRoles;
use App\Services\DocumentOtpService;
use App\Services\DocumentPriorityService;
use App\Services\EmployeService;
use App\Services\TelegramService;
use Illuminate\Support\Facades\Log;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

/**
 * IT priyomka xavfsizlik punktlari (issue #50, #52): kodsiz tasdiqlash, kod muddati va urinishlar,
 * rol/egalik tekshiruvi, o'chirilgan xodim, ro'yxatdan o'tish, 1C sinxronlash, xodim huquqlari.
 */
beforeEach(function () {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.database' => 'stockly',
    ]);

    cleanupSecurityFixtures();
});

afterEach(function () {
    cleanupSecurityFixtures();
    MockClient::destroyGlobal();
});

const SECURITY_PHONES = [
    'frp' => 998900000401,
    'other_frp' => 998900000402,
    'boss' => 998900000403,
    'director' => 998900000404,
    'admin' => 998900000405,
    'buxgalter' => 998900000406,
    'new' => 998900000407,
];

function cleanupSecurityFixtures(): void
{
    $type = DocumentType::where('code', 'TST-SEC')->first();
    if ($type) {
        $documentIds = Documents::where('type', $type->id)->pluck('id');
        DocumentReturned::whereIn('document_id', $documentIds)->delete();
        DocumentPriority::whereIn('document_id', $documentIds)->delete();
        Documents::whereIn('id', $documentIds)->delete();
        DocumentPriorityConfig::where('type_id', $type->id)->delete();
        $type->delete();
    }

    LogSms::whereIn('phone', array_values(SECURITY_PHONES))->delete();
    User::whereIn('phone', array_values(SECURITY_PHONES))->delete();
    DepList::where('dep_code', 'TST-SEC')->delete();
}

/**
 * @return array{type: DocumentType, users: array<string, User>}
 */
function createSecurityFixtures(): array
{
    $roles = ['frp' => 'frp', 'other_frp' => 'frp', 'boss' => 'header_frp', 'director' => 'director', 'admin' => 'admin', 'buxgalter' => 'buxgalter'];

    $users = [];
    foreach ($roles as $key => $role) {
        UserRoles::firstOrCreate(['title' => $role], ['name' => $role, 'is_active' => 1]);
        $users[$key] = User::create([
            'phone' => SECURITY_PHONES[$key],
            'name' => 'Security '.$key,
            'type' => $role,
            'password' => bcrypt('password'),
            'chat_id' => '100'.$key,
        ]);
    }

    $type = DocumentType::create([
        'code' => 'TST-SEC',
        'title' => 'Тестовый безопасность',
        'workflow_type' => DocumentType::WORKFLOW_SEQUENTIAL,
        'requires_deputy_approval' => false,
        'is_active' => true,
    ]);

    foreach ([1 => 'frp', 2 => 'header_frp', 3 => 'buxgalter'] as $ordering => $role) {
        DocumentPriorityConfig::create(['type_id' => $type->id, 'ordering' => $ordering, 'user_role' => $role]);
    }

    return ['type' => $type, 'users' => $users];
}

function makeSecurityDraft(array $fx): Documents
{
    $author = $fx['users']['frp'];
    $document = Documents::create([
        'user_id' => $author->id,
        'author_id' => $author->id,
        'number' => '2026/'.rand(40000, 49999),
        'type' => $fx['type']->id,
        'date_order' => date('Y-m-d'),
        'status' => 1,
        'is_draft' => 1,
    ]);

    (new DocumentPriorityService)->createPriority($document->id, $document->type, $author->type);

    return $document->fresh();
}

function makeSecuritySentDocument(array $fx): Documents
{
    $document = makeSecurityDraft($fx);
    $document->update(['is_draft' => 0, 'status' => 2]);

    return $document->fresh();
}

/**
 * @return array{token: string, code: string}
 */
function issueSecurityOtp(int $documentId, string $action = DocumentOtpService::ACTION_CONFIRM): array
{
    test()->startSession();

    return app(DocumentOtpService::class)->issue($documentId, auth()->id(), $action);
}

// ---------- Tasdiqlash kodi ----------

test('the act cannot be moved forward without a confirmation code', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['frp']);

    $this->postJson("/documents/{$document->id}/send-to-next")->assertNotFound();
    $this->postJson(route('documents.confirm-code', $document->id), ['code' => '123456', 'token' => 'none'])
        ->assertStatus(400);

    expect((int) $document->fresh()->is_draft)->toBe(1);
    expect($document->fresh()->status)->toBe(1);
});

test('the author sends a draft with a valid code', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['frp']);
    approveDocumentWithOtp($document->id)->assertOk();

    expect((int) $document->fresh()->is_draft)->toBe(0);
    expect($document->fresh()->status)->toBe(2);
});

test('a wrong code is rejected and the code is locked after five attempts', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['frp']);
    $otp = issueSecurityOtp($document->id);
    $wrong = $otp['code'] === '111111' ? '222222' : '111111';

    for ($i = 0; $i < DocumentOtpService::MAX_ATTEMPTS; $i++) {
        $this->postJson(route('documents.confirm-code', $document->id), ['code' => $wrong, 'token' => $otp['token']])
            ->assertStatus(400)
            ->assertJsonPath('errors.message', 'Неверный код подтверждения');
    }

    $this->postJson(route('documents.confirm-code', $document->id), ['code' => $otp['code'], 'token' => $otp['token']])
        ->assertStatus(400)
        ->assertJsonPath('errors.message', 'Превышено число попыток. Запросите новый код.');

    expect((int) $document->fresh()->is_draft)->toBe(1);
});

test('an expired code is rejected', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['frp']);
    $otp = issueSecurityOtp($document->id);

    $this->travel(DocumentOtpService::TTL_MINUTES + 1)->minutes();

    $this->postJson(route('documents.confirm-code', $document->id), ['code' => $otp['code'], 'token' => $otp['token']])
        ->assertStatus(400)
        ->assertJsonPath('errors.message', 'Срок действия кода истёк. Запросите новый код.');

    expect((int) $document->fresh()->is_draft)->toBe(1);
});

test('a code is single-use and bound to its act and action', function () {
    $fx = createSecurityFixtures();
    $first = makeSecurityDraft($fx);
    $second = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['frp']);
    $otp = issueSecurityOtp($first->id);

    $this->postJson(route('documents.confirm-code', $second->id), ['code' => $otp['code'], 'token' => $otp['token']])
        ->assertStatus(400);
    expect((int) $second->fresh()->is_draft)->toBe(1);

    $this->postJson(route('documents.confirm-code', $first->id), ['code' => $otp['code'], 'token' => $otp['token']])
        ->assertOk();

    // Xuddi shu kod bilan boshliq bosqichini ham "tasdiqlab" bo'lmaydi
    $this->actingAs($fx['users']['boss']);
    $this->postJson(route('documents.confirm-code', $first->id), ['code' => $otp['code'], 'token' => $otp['token']])
        ->assertStatus(400);
    expect($first->fresh()->status)->toBe(2);
});

test('the code is sent to Telegram but never stored or logged in plain text', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $sentMessage = null;
    $this->mock(TelegramService::class, function ($mock) use (&$sentMessage) {
        $mock->shouldReceive('sendMessage')->once()->andReturnUsing(function ($chatId, $message) use (&$sentMessage) {
            $sentMessage = $message;

            return true;
        });
    });
    Log::spy();

    $this->actingAs($fx['users']['frp']);
    $this->postJson(route('documents.send-otp'), ['document_id' => $document->id, 'type' => 'confirm'])
        ->assertOk()
        ->assertJsonPath('success', true);

    preg_match('/<b>(\d{6})<\/b>/', (string) $sentMessage, $matches);
    $code = $matches[1];

    expect(json_encode(session()->all()))->not->toContain($code);
    Log::shouldNotHaveReceived('info');
});

// ---------- Kim tasdiqlaydi / rad etadi ----------

test('another employee cannot send somebody else\'s draft', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['other_frp']);
    approveDocumentWithOtp($document->id)
        ->assertStatus(400)
        ->assertJsonPath('errors.message', 'Отправить АКТ может только его автор');

    $this->postJson(route('documents.send-otp'), ['document_id' => $document->id, 'type' => 'confirm'])
        ->assertStatus(422);

    expect((int) $document->fresh()->is_draft)->toBe(1);
});

test('only the employee whose stage it is can approve a sent act', function () {
    $fx = createSecurityFixtures();
    $document = makeSecuritySentDocument($fx);

    foreach (['frp', 'other_frp', 'director', 'buxgalter', 'admin'] as $key) {
        $this->actingAs($fx['users'][$key]);
        approveDocumentWithOtp($document->id)->assertStatus(400);
        expect($document->fresh()->status)->toBe(2);
    }

    $this->actingAs($fx['users']['boss']);
    approveDocumentWithOtp($document->id)->assertOk();
    expect($document->fresh()->status)->toBe(3);

    $this->actingAs($fx['users']['buxgalter']);
    approveDocumentWithOtp($document->id)->assertOk();
    expect((int) $document->fresh()->is_finished)->toBe(1);

    approveDocumentWithOtp($document->id)->assertStatus(400);
});

test('only the employee whose stage it is can reject a sent act', function () {
    $fx = createSecurityFixtures();
    $document = makeSecuritySentDocument($fx);
    $this->mock(TelegramService::class, fn ($mock) => $mock->shouldReceive('notifyDocumentReturned')->zeroOrMoreTimes());

    foreach (['frp', 'director', 'buxgalter'] as $key) {
        $this->actingAs($fx['users'][$key]);
        $otp = issueSecurityOtp($document->id, DocumentOtpService::ACTION_REJECT);
        $this->postJson(route('documents.reject-code', $document->id), ['code' => $otp['code'], 'token' => $otp['token'], 'note' => 'Нет'])
            ->assertStatus(400);
        expect((int) $document->fresh()->is_returned)->toBe(0);
    }

    $this->actingAs($fx['users']['boss']);

    // Tasdiqlash uchun olingan kod bilan rad etib bo'lmaydi
    $confirmOtp = issueSecurityOtp($document->id);
    $this->postJson(route('documents.reject-code', $document->id), ['code' => $confirmOtp['code'], 'token' => $confirmOtp['token'], 'note' => 'Нет'])
        ->assertStatus(400);
    expect((int) $document->fresh()->is_returned)->toBe(0);

    $otp = issueSecurityOtp($document->id, DocumentOtpService::ACTION_REJECT);
    $this->postJson(route('documents.reject-code', $document->id), ['code' => $otp['code'], 'token' => $otp['token'], 'note' => 'Не хватает данных'])
        ->assertOk();
    expect((int) $document->fresh()->is_returned)->toBe(1);
});

test('only the author can edit a draft', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['other_frp']);
    $this->put(route('documents.update', $document->id), [
        'number' => $document->number,
        'document_type_id' => $fx['type']->id,
        'main_tool' => 'Чужое изменение',
        'products' => [['product_name' => 'Кабель UTP', 'measure' => 'м', 'quantity' => 1, 'amount' => 10]],
    ])->assertSessionHas('error', 'Изменить АКТ может только его автор');

    expect($document->fresh()->main_tool)->not->toBe('Чужое изменение');
    expect($document->fresh()->author_id)->toBe($fx['users']['frp']->id);
});

test('an act can be opened only by its author, chain participants and management', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['other_frp'])->get(route('documents.show', $document->id))->assertForbidden();
    $this->actingAs($fx['users']['frp'])->get(route('documents.show', $document->id))->assertSuccessful();
    $this->actingAs($fx['users']['boss'])->get(route('documents.show', $document->id))->assertSuccessful();
    $this->actingAs($fx['users']['admin'])->get(route('documents.show', $document->id))->assertSuccessful();
});

test('the edit page of an act opens only for its author', function () {
    $fx = createSecurityFixtures();
    $document = makeSecurityDraft($fx);

    $this->actingAs($fx['users']['other_frp'])->get(route('documents.edit', $document->id))->assertForbidden();
    $this->actingAs($fx['users']['boss'])->get(route('documents.edit', $document->id))->assertForbidden();
});

// ---------- Kirish ----------

test('a deactivated employee cannot log in', function () {
    $fx = createSecurityFixtures();
    $user = $fx['users']['frp'];

    User::where('id', $user->id)->update(['is_active' => 0]);
    $this->post(route('login.store'), ['phone' => '+'.$user->phone, 'password' => 'password'])
        ->assertSessionHasErrors(['phone' => 'Неверный номер телефона или пароль.']);
    $this->assertGuest();

    User::where('id', $user->id)->update(['is_active' => 1]);
    $this->post(route('login.store'), ['phone' => '+'.$user->phone, 'password' => 'password'])
        ->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

test('an open session is closed once the employee is deactivated', function () {
    $fx = createSecurityFixtures();
    $user = $fx['users']['frp'];

    $this->actingAs($user);
    User::where('id', $user->id)->update(['is_active' => 0]);
    $user->refresh();

    $this->get(route('documents.index'))->assertRedirect(route('login'));
    $this->assertGuest();
});

// ---------- 1C sinxronlash ----------

test('only management roles can start a 1C refresh', function () {
    $fx = createSecurityFixtures();

    foreach (['frp', 'boss'] as $key) {
        $this->actingAs($fx['users'][$key]);
        $this->postJson(route('api.warehouses.refresh'))->assertForbidden();
        $this->postJson(route('api.basic-resources.refresh'))->assertForbidden();
    }
});

// ---------- Xodimlar ----------

test('only an administrator can change an employee phone, role and warehouse', function () {
    $fx = createSecurityFixtures();
    $target = $fx['users']['other_frp'];

    $this->actingAs($fx['users']['director']);
    $this->put(route('employees.update', $target->id), [
        'name' => 'Renamed By Director',
        'phone' => (string) SECURITY_PHONES['new'],
        'type' => 'admin',
    ])->assertRedirect(route('employees.index'));

    $target->refresh();
    expect($target->name)->toBe('Renamed By Director');
    expect($target->type)->toBe('frp');
    expect((int) $target->phone)->toBe(SECURITY_PHONES['other_frp']);

    $this->actingAs($fx['users']['admin']);
    $this->put(route('employees.update', $target->id), [
        'name' => 'Renamed By Admin',
        'type' => 'buxgalter',
    ])->assertRedirect(route('employees.index'));

    expect($target->fresh()->type)->toBe('buxgalter');
});

test('only an administrator can create another administrator', function () {
    $fx = createSecurityFixtures();
    DepList::create(['dep_code' => 'TST-SEC', 'title' => 'Тест', 'is_active' => 1]);

    $payload = [
        'name' => 'New Admin',
        'phone' => (string) SECURITY_PHONES['new'],
        'password' => 'secret-pass-1',
        'type' => 'admin',
        'dep_code' => 'TST-SEC',
    ];

    $this->actingAs($fx['users']['buxgalter']);
    $this->post(route('employees.store'), $payload)->assertForbidden();

    expect(User::where('phone', SECURITY_PHONES['new'])->exists())->toBeFalse();
});

test('the new employee password is not written to the sms log in plain text', function () {
    createSecurityFixtures();
    DepList::create(['dep_code' => 'TST-SEC', 'title' => 'Тест', 'is_active' => 1]);
    MockClient::global([SendSmsRequest::class => MockResponse::make(['message_id' => 1], 200)]);

    (new EmployeService)->createEmployee([
        'name' => 'New Employee',
        'phone' => (string) SECURITY_PHONES['new'],
        'password' => 'secret-pass-1',
        'type' => 'buxgalter',
        'dep_code' => 'TST-SEC',
    ]);

    $log = LogSms::where('phone', SECURITY_PHONES['new'])->latest('id')->first();
    expect($log)->not->toBeNull();
    expect($log->text)->not->toContain('secret-pass-1');
    expect($log->text)->toContain('********');
});
