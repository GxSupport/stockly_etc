<?php

use App\Models\Warehouse;
use App\Services\ProductService;
use Illuminate\Support\Facades\Http;

/**
 * 1С get_stock_wh `wh_code` parametrida sklad Код emas, УИД kutadi.
 */
function stockWhWarehouse(string $title = 'Склад', ?string $uid = 'e613c384-7f20-11dd-b658-0030058823c4'): Warehouse
{
    return new Warehouse(['code' => '1137', 'uid' => $uid, 'title' => $title]);
}

/**
 * Issue #24: «Добавить товар» ro'yxati 1C ning get_stock_wh?date=&wh_code= metodidan olinadi.
 */
test('getProductsList calls get_stock_wh with today date and warehouse uid and maps the response', function () {
    config(['services.one_c.base_url' => 'http://one-c.test:8083', 'services.one_c.basic_auth' => 'dGVzdDp0ZXN0']);

    Http::fake([
        'one-c.test:8083/base2/hs/CarData/get_stock_wh*' => Http::response([
            [
                'Счет' => '10.80',
                'Субконто1' => 'Модем ADSL TD-8616 внешн.',
                'Субконто2' => 'МОЛ-Самарканд - Бобокулов Зохид/Менеджер региона',
                'Субконто3' => 'Документ расчетов ETC00000003 от 31.12.2012',
                'СуммаОстаток' => '201 000',
                'КоличествоОстаток' => '3',
            ],
        ]),
    ]);

    $products = app(ProductService::class)->getProductsList(stockWhWarehouse('Склад Самарканд'));

    Http::assertSent(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), 'http://one-c.test:8083/base2/hs/CarData/get_stock_wh')
            && $query['wh_code'] === 'e613c384-7f20-11dd-b658-0030058823c4'
            && $query['date'] === date('d.m.Y')
            && $request->hasHeader('Authorization', 'Basic '.config('services.one_c.basic_auth'));
    });

    expect($products)->toHaveCount(1);
    expect($products[0]->name)->toBe('Модем ADSL TD-8616 внешн.');
    expect($products[0]->count)->toBe('3');
    expect($products[0]->price)->toBe(67000.0);
    expect($products[0]->warehouse_code)->toBe('1137');
    expect($products[0]->warehouse)->toBe('Склад Самарканд');
    expect($products[0]->nomenclature)->toBe('Модем ADSL TD-8616 внешн.');
});

test('getProductsList passes the explicit date through in dd.mm.yyyy', function () {
    Http::fake(['*' => Http::response([])]);

    app(ProductService::class)->getProductsList(stockWhWarehouse(), '01.02.2026');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'date=01.02.2026'));
});

test('mapStockWhItems cleans dirty names, parses spaced and comma numbers, and merges duplicate rows', function () {
    $service = app(ProductService::class);

    $products = $service->mapStockWhItems([
        [
            'Субконто1' => "53030008\t\tEchoLife HG510,1ADSL/ADSL2+-4LAN,230V AC вход",
            'Субконто3' => 'Документ 1',
            'СуммаОстаток' => '452 913,81',
            'КоличествоОстаток' => '2',
        ],
        [
            'Субконто1' => "53030008\t\tEchoLife HG510,1ADSL/ADSL2+-4LAN,230V AC вход",
            'Субконто3' => 'Документ 2',
            'СуммаОстаток' => '100 000',
            'КоличествоОстаток' => '1',
        ],
        [
            'Субконто1' => '',
            'СуммаОстаток' => '5',
            'КоличествоОстаток' => '5',
        ],
    ], '1137', 'Склад');

    expect($products)->toHaveCount(1);
    expect($products[0]->name)->toBe('EchoLife HG510,1ADSL/ADSL2+-4LAN,230V AC вход');
    expect($products[0]->count)->toBe('3');
    expect($products[0]->price)->toBe(184304.6);
    expect($products[0]->measure)->toBe('шт.');
});

test('parseOneCNumber handles 1C string formats', function (mixed $input, float $expected) {
    expect(app(ProductService::class)->parseOneCNumber($input))->toBe($expected);
})->with([
    'spaces' => ['201 000', 201000.0],
    'nbsp' => ["201\u{00A0}000", 201000.0],
    'comma decimal' => ['452 913,81', 452913.81],
    'dot decimal' => ['1 234.5', 1234.5],
    'thousands comma with dot decimal' => ['1,234.56', 1234.56],
    'empty' => ['', 0.0],
    'null' => [null, 0.0],
    'garbage' => ['abc', 0.0],
    'int' => [3, 3.0],
]);

test('cleanStockWhName strips leading code and tabs but keeps plain names', function () {
    $service = app(ProductService::class);

    expect($service->cleanStockWhName("53030008\t\tEchoLife HG510"))->toBe('EchoLife HG510');
    expect($service->cleanStockWhName('Модем ADSL TD-8616 внешн.'))->toBe('Модем ADSL TD-8616 внешн.');
    expect($service->cleanStockWhName("  Кабель   UTP\tcat5e "))->toBe('Кабель UTP cat5e');
});

test('getProductsList returns an empty list when 1C responds with a non-array body', function () {
    Http::fake(['*' => Http::response('null')]);

    expect(app(ProductService::class)->getProductsList(stockWhWarehouse()))->toBe([]);
});

test('getProductsList throws a readable error when 1C fails', function () {
    Http::fake(['*' => Http::response('', 500)]);

    app(ProductService::class)->getProductsList(stockWhWarehouse());
})->throws(Exception::class, 'Ошибка подключения к серверу');

test('getWarehouseOsList sends warehouse uid, maps the OS register and the ETC code (issues #27, #44)', function () {
    config(['services.one_c.base_url' => 'http://one-c.test:8083', 'services.one_c.basic_auth' => 'dGVzdDp0ZXN0']);

    Http::fake([
        'one-c.test:8083/base2/hs/CarData/goods/goodsget_stock_leftover_os*' => Http::response([
            [
                'ОсновноеСредство' => 'IAD - 132 на узле10582 "Alfa Profil"',
                'ОсновноеСредствоКод' => 'ETC002623    ',
                'Склад' => '" ALFA PROFIL" Яшнаб. р-н',
                'СтоимостьОстаток' => '10 550 000',
                'КоличествоОстаток' => '0',
            ],
        ]),
    ]);

    $warehouse = new Warehouse(['code' => 'ETC005793', 'uid' => '98e0c995-f46d-11e4-8018-f80f41f554cd', 'title' => 'ALFA PROFIL']);

    $products = app(ProductService::class)->getWarehouseOsList($warehouse);

    Http::assertSent(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['whCode'] === '98e0c995-f46d-11e4-8018-f80f41f554cd' && $query['date'] === date('d.m.Y');
    });

    expect($products)->toHaveCount(1);
    expect($products[0]->nomenclature)->toBe('ETC002623    ');
    expect($products[0]->code)->toBe('ETC002623');
    expect($products[0]->warehouse_code)->toBe('ETC005793');
    expect($products[0]->price)->toBe(10550000.0);
    expect($products[0]->count)->toBe('0');
});

test('getProductsList refuses a warehouse without 1C uid and does not call 1C', function () {
    Http::fake();

    expect(fn () => app(ProductService::class)->getProductsList(stockWhWarehouse(uid: null)))
        ->toThrow(Exception::class, 'У склада нет УИД 1С — обновите список складов');

    Http::assertNothingSent();
});

test('mapStockWhItems takes the ETC code when 1C sends ОсновноеСредствоКод and leaves it null otherwise (issue #44)', function () {
    $products = app(ProductService::class)->mapStockWhItems([
        ['Субконто1' => 'Кабель FTP cat5e', 'ОсновноеСредствоКод' => ' ETC002623 ', 'СуммаОстаток' => '100', 'КоличествоОстаток' => '1'],
        ['Субконто1' => 'Кабель FTP cat5e', 'ОсновноеСредствоКод' => 'ETC002623', 'СуммаОстаток' => '100', 'КоличествоОстаток' => '1'],
        ['Субконто1' => 'Зонтик', 'СуммаОстаток' => '195 000', 'КоличествоОстаток' => '3'],
    ], '1137', 'Склад');

    expect($products)->toHaveCount(2);
    expect($products[0]->code)->toBe('ETC002623');
    expect($products[0]->count)->toBe('2');
    expect($products[1]->code)->toBeNull();
});

test('mapStockWhItems also takes the ETC code from НоменклатураКод (issue #44)', function () {
    $products = app(ProductService::class)->mapStockWhItems([
        ['Субконто1' => 'Розетка RJ45', 'НоменклатураКод' => 'ETC000111  ', 'СуммаОстаток' => '50', 'КоличествоОстаток' => '5'],
    ], '1137', 'Склад');

    expect($products[0]->code)->toBe('ETC000111');
});

test('mapStockWhItems keeps same-named products with different ETC codes apart and keys them by code (issue #44)', function () {
    $products = app(ProductService::class)->mapStockWhItems([
        ['Субконто1' => 'Пач антенна WM-PAS-12', 'НоменклатураКод' => '901006230', 'СуммаОстаток' => '100', 'КоличествоОстаток' => '1'],
        ['Субконто1' => 'Пач антенна WM-PAS-12', 'НоменклатураКод' => '901006458', 'СуммаОстаток' => '300', 'КоличествоОстаток' => '2'],
        ['Субконто1' => 'Пач антенна WM-PAS-12', 'НоменклатураКод' => '901006230', 'СуммаОстаток' => '100', 'КоличествоОстаток' => '1'],
        ['Субконто1' => 'Зонтик', 'СуммаОстаток' => '195 000', 'КоличествоОстаток' => '3'],
    ], '1137', 'Склад');

    expect($products)->toHaveCount(3);

    expect($products[0]->code)->toBe('901006230');
    expect($products[0]->nomenclature)->toBe('901006230');
    expect($products[0]->name)->toBe('Пач антенна WM-PAS-12');
    expect($products[0]->count)->toBe('2');
    expect($products[0]->price)->toBe(100.0);

    expect($products[1]->code)->toBe('901006458');
    expect($products[1]->count)->toBe('2');
    expect($products[1]->price)->toBe(150.0);

    expect($products[2]->code)->toBeNull();
    expect($products[2]->nomenclature)->toBe('Зонтик');
});

test('mapStockWhItems takes the unit of measure from 1C and falls back to шт. (issue #59)', function () {
    $products = app(ProductService::class)->mapStockWhItems([
        ['Субконто1' => 'Кабель UTP', 'НоменклатураКод' => 'ETC000201', 'ЕдИзм' => 'м ', 'СуммаОстаток' => '250', 'КоличествоОстаток' => '12,5'],
        ['Субконто1' => 'Розетка RJ45', 'НоменклатураКод' => 'ETC000202', 'СуммаОстаток' => '50', 'КоличествоОстаток' => '5'],
    ], '1137', 'Склад');

    expect($products[0]->measure)->toBe('м')
        ->and($products[0]->count)->toBe('12.5')
        ->and($products[1]->measure)->toBe('шт.');
});
