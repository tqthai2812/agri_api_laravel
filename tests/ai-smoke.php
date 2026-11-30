<?php
// Chỉ dùng SQLite :memory: và API giả lập; không bootstrap app thật hoặc đọc .env.
require __DIR__ . "/Support/AiFixture.php";
use App\Services\Ai\{
    AiCatalog,
    AiQuantityCalculator,
    AiFault,
    AiChatEngine,
    AiChatSessions,
    AiTools,
    GeminiClient,
    AiBudget,
};
use App\Support\AiDecimal as D;
use Illuminate\Support\Facades\{DB, Http, Cache, Facade};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Str;
$results = [];
$assertions = 0;
function eq($a, $b, $message = "")
{
    global $assertions;
    $assertions++;
    if ($a !== $b) {
        throw new RuntimeException(
            $message .
                " expected " .
                json_encode($b, JSON_UNESCAPED_UNICODE) .
                " got " .
                json_encode($a, JSON_UNESCAPED_UNICODE),
        );
    }
}
function yes($a, $message = "")
{
    eq((bool) $a, true, $message);
}
function fault(callable $f, string $status)
{
    try {
        $f();
    } catch (AiFault $e) {
        eq($e->status, $status);
        return;
    }
    throw new RuntimeException("Expected " . $status);
}
function test(string $name, callable $f)
{
    global $results;
    try {
        $f();
        $results[] = ["name" => $name, "passed" => true];
    } catch (Throwable $e) {
        $results[] = [
            "name" => $name,
            "passed" => false,
            "error" => get_class($e) . ": " . $e->getMessage(),
            "location" => $e->getFile() . ":" . $e->getLine(),
        ];
    }
}
function fakeHttp($callback)
{
    global $app;
    $app->instance(Factory::class, new Factory());
    Facade::clearResolvedInstance(Factory::class);
    Http::preventStrayRequests();
    Http::fake($callback);
}
$catalog = app(AiCatalog::class);
$calculator = app(AiQuantityCalculator::class);
$context = ["crop_id" => 1, "purpose_id" => 1];
$calcArgs = [
    "guide_id" => 1,
    "package_id" => 1,
    "target" => "total",
    "area_m2" => "2000",
];
test(
    "Decimal multiplication preserves large values",
    fn() => eq(
        D::mul("99999999999999", "100000000000000"),
        "9999999999999900000000000000",
    ),
);
test("Decimal divide and ceiling on exact rational", function () {
    eq(D::div("100000001", "1000000"), ["100", "1"]);
    eq(D::ceilPackages(["100000001", "1000000"], "100000000"), "2");
    eq(D::ceilPackages(["100", "1"], "100000000"), "1");
});
test("Reject exponent, comma, negative, zero input", function () {
    foreach (["1e3", "2,5", "-1", "0"] as $v) {
        fault(fn() => D::scaled($v), "invalid_input");
    }
});
test("ATS uses eligible lots minus active holds", function () use ($catalog) {
    $c = $catalog->card(1);
    eq($c["available_to_sell"], 6);
    eq($c["max_quantity_per_order"], 3);
    eq($catalog->card(2)["max_quantity_per_order"], 999);
    yes(!isset($c["quantity_available"]));
    yes(!isset($c["cost_price"]));
});
test("Hidden product never has public card", function () use ($catalog) {
    DB::table("products")
        ->where("id", 1)
        ->update(["is_show" => false]);
    eq($catalog->card(1), null);
    DB::table("products")
        ->where("id", 1)
        ->update(["is_show" => true]);
});
test("Alias ambiguity returns both catalog choices", function () use (
    $catalog,
) {
    eq(count($catalog->options("crop", "bắp-test")), 2);
});
test("Crop change clears incompatible stage", function () use ($catalog) {
    $next = $catalog->mergeContext(
        ["crop_id" => 1, "growth_stage_id" => 1, "purpose_id" => 1],
        ["crop_id" => 2],
    );
    yes(!isset($next["growth_stage_id"]));
    eq($next["purpose_id"], 1);
});
test(
    "Stage from another crop rejected",
    fn() => fault(
        fn() => $catalog->mergeContext(
            ["crop_id" => 1],
            ["growth_stage_id" => 2],
        ),
        "no_catalog_match",
    ),
);
test("Unknown scope is not all stages", function () use ($catalog) {
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["growth_stage_scope" => "unspecified"]);
    eq(
        $catalog
            ->guides([
                "crop_id" => 1,
                "purpose_id" => 1,
                "growth_stage_id" => 1,
            ])
            ->count(),
        0,
    );
    eq(
        $catalog
            ->guides(["crop_id" => 1, "purpose_id" => 1, "advisory" => true])
            ->count(),
        0,
    );
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["growth_stage_scope" => "all"]);
});
test("Conditions must belong to same guide and variant", function () use (
    $catalog,
) {
    $g = (array) DB::table("product_usage_guides")->where("id", 1)->first();
    unset($g["id"]);
    $g["crop_id"] = 2;
    $g["purpose_id"] = 2;
    DB::table("product_usage_guides")->insert($g);
    eq(
        $catalog
            ->packages(["crop_id" => 1, "purpose_id" => 2, "advisory" => true])
            ->count(),
        0,
    );
    eq(
        $catalog
            ->packages(["crop_id" => 1, "purpose_id" => 1, "advisory" => true])
            ->where("product_packages.id", 3)
            ->count(),
        0,
    );
});
test("Disabled guide never participates", function () use ($catalog) {
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["is_active" => false]);
    eq($catalog->guide(1), null);
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["is_active" => true]);
});
test(
    "Area interval, ceil packages, exact money and unknown isolation",
    function () use ($calculator, $calcArgs, $context) {
        $c = $calculator->calculate($calcArgs, $context);
        eq($c["amount_min"], "50.000000");
        eq($c["amount_max"], "100.000000");
        eq($c["packages_min"], "1");
        eq($c["packages_max"], "1");
        eq($c["goods_total_min"], "120000.00");
        eq($c["pre_harvest_days"], null);
    },
);
test("One millionth above package boundary buys next package", function () use (
    $calculator,
    $calcArgs,
    $context,
) {
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["dose_per_ha_max" => "500.000005"]);
    $c = $calculator->calculate($calcArgs, $context);
    eq($c["amount_max"], "100.000001");
    eq($c["packages_max"], "2");
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["dose_per_ha_max" => "500.000000"]);
});
test("Water and area bounds intersect, never average", function () use (
    $calculator,
    $calcArgs,
    $context,
) {
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update([
            "dose_per_liter_min" => "0.100000",
            "dose_per_liter_max" => "0.200000",
        ]);
    $c = $calculator->calculate($calcArgs + ["water_l" => "300"], $context);
    eq($c["amount_min"], "50.000000");
    eq($c["amount_max"], "60.000000");
    fault(
        fn() => $calculator->calculate($calcArgs, $context),
        "insufficient_calculation_data",
    );
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["dose_per_liter_min" => null, "dose_per_liter_max" => null]);
});
test("Water per hectare checked simultaneously", function () use (
    $calculator,
    $calcArgs,
    $context,
) {
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update([
            "water_l_per_ha_min" => "1000.000000",
            "water_l_per_ha_max" => "2000.000000",
        ]);
    fault(
        fn() => $calculator->calculate(
            $calcArgs + ["water_l" => "20"],
            $context,
        ),
        "no_verified_match",
    );
    $c = $calculator->calculate($calcArgs + ["water_l" => "300"], $context);
    eq($c["amount_min"], "50.000000");
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update(["water_l_per_ha_min" => null, "water_l_per_ha_max" => null]);
});
test("Incompatible units and piece refused", function () use (
    $calculator,
    $calcArgs,
    $context,
) {
    foreach (["kg", "piece"] as $unit) {
        DB::table("product_packages")
            ->where("id", 1)
            ->update(["unit" => $unit]);
        fault(
            fn() => $calculator->calculate($calcArgs, $context),
            "insufficient_calculation_data",
        );
    }
    DB::table("product_packages")
        ->where("id", 1)
        ->update(["unit" => "ml"]);
});
test(
    "Wrong variant is not usable for calculation",
    fn() => fault(
        fn() => $calculator->calculate(
            array_replace($calcArgs, ["package_id" => 3]),
            $context,
        ),
        "no_verified_match",
    ),
);
test(
    "One tank does not infer total water or area",
    fn() => fault(
        fn() => $calculator->calculate(
            [
                "guide_id" => 1,
                "package_id" => 1,
                "target" => "one_tank",
                "water_l" => "16",
            ],
            $context,
        ),
        "insufficient_calculation_data",
    ),
);
test("Text-only guide is valid but not calculable", function () use (
    $calculator,
    $calcArgs,
    $context,
) {
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update([
            "dose_per_ha_min" => null,
            "dose_per_ha_max" => null,
            "dose_unit" => null,
        ]);
    fault(
        fn() => $calculator->calculate($calcArgs, $context),
        "insufficient_calculation_data",
    );
    DB::table("product_usage_guides")
        ->where("id", 1)
        ->update([
            "dose_per_ha_min" => "250.000000",
            "dose_per_ha_max" => "500.000000",
            "dose_unit" => "ml",
        ]);
});
test("Insufficient stock separated from unknown quantities", function () use (
    $calculator,
    $calcArgs,
    $context,
) {
    $c = $calculator->calculate(
        array_replace($calcArgs, ["area_m2" => "100000"]),
        $context,
    );
    eq($c["status"], "stock_insufficient");
    eq($c["packages_min"], "25");
});
test("Tools deny arbitrary function and URL/SQL parameters", function () {
    $t = app(AiTools::class);
    fault(
        fn() => $t->run("run_sql", ["sql" => "select * from users"]),
        "invalid_input",
    );
    fault(
        fn() => $t->run("get_product_details", [
            "package_id" => 1,
            "url" => "https://bad.test",
        ]),
        "invalid_input",
    );
});
test(
    "Ordinal references prior ordered list, re-reads latest price",
    function () {
        $t = app(AiTools::class);
        $t->lastPackages = [2, 1];
        DB::table("product_packages")
            ->where("id", 1)
            ->update(["price" => "130000.00"]);
        $r = $t->run("get_product_details", ["ordinal" => 2]);
        eq($r["card"]["package_id"], 1);
        eq((float) $r["card"]["price"], 130000.0);
        DB::table("product_packages")
            ->where("id", 1)
            ->update(["price" => "120000.00"]);
    },
);
test("Cheaper preserves confirmed filter", function () {
    $t = app(AiTools::class);
    $t->context = ["crop_id" => 1, "purpose_id" => 1];
    $t->lastPackages = [1, 2];
    $t->lastAdvisory = true;
    $t->lastQuery = "";
    $r = $t->run("search_products", [
        "query" => "rẻ hơn",
        "advisory" => true,
        "mode" => "cheaper",
    ]);
    eq(array_column($r["cards"], "package_id"), [2]);
});
function fixtureEngine(): AiChatEngine
{
    return new class extends AiChatEngine {
        public int $calls = 0;
        public function __construct() {}
        public function answer(
            array $state,
            string $message,
            ?array $selected,
        ): array {
            $this->calls++;
            return [
                "answer" => [
                    "id" => (string) Str::uuid(),
                    "role" => "assistant",
                    "text" => "Phản hồi fixture",
                    "status" => "ok",
                    "cards" => [],
                    "options" => [],
                ],
                "context" => ["crop_id" => 1],
                "last_packages" => [2, 1],
                "last_query" => "fixture",
                "offered_options" => [],
                "pending_question" => null,
            ];
        }
    };
}
$engine = fixtureEngine();
$sessions = new AiChatSessions($engine);
$request = req();
$payload = [
    "chat_id" => null,
    "client_message_id" => (string) Str::uuid(),
    "message" => "fixture",
];
$first = null;
test("First message idempotency and reload", function () use (
    $sessions,
    $request,
    $payload,
    $engine,
    &$first,
) {
    $first = $sessions->send($request, $payload);
    $again = $sessions->send($request, $payload);
    eq($again, $first);
    eq($engine->calls, 1);
    eq(count($sessions->read($request, $first["chat_id"])["messages"]), 2);
});
test("Same client ID with changed text is denied", function () use (
    $sessions,
    $request,
    $payload,
    &$first,
) {
    fault(
        fn() => $sessions->send(
            $request,
            array_replace($payload, [
                "chat_id" => $first["chat_id"],
                "message" => "changed",
            ]),
        ),
        "invalid_input",
    );
});
test("Chat ID does not grant another session access", function () use (
    $sessions,
    &$first,
) {
    fault(
        fn() => $sessions->read(req("session-other"), $first["chat_id"]),
        "session_expired",
    );
});
test(
    "Guest, login, logout and different account never share owner",
    function () use ($sessions) {
        $a = $sessions->owner(req("same-session", 0));
        $b = $sessions->owner(req("same-session", 1));
        $c = $sessions->owner(req("same-session", 2));
        yes($a !== $b && $b !== $c && $a !== $c);
    },
);
test("Session lock stops concurrent processing", function () use (
    $sessions,
    $request,
    $payload,
    &$first,
) {
    $lock = $sessions->cache()->lock("ai:turn:" . $first["chat_id"], 120);
    $lock->get();
    fault(
        fn() => $sessions->send(
            $request,
            array_replace($payload, [
                "chat_id" => $first["chat_id"],
                "client_message_id" => (string) Str::uuid(),
            ]),
        ),
        "chat_busy",
    );
    $lock->release();
});
test("Expiry is explicit and new conversation separate", function () use (
    $sessions,
    $request,
    &$first,
) {
    $sessions->delete($request, $first["chat_id"]);
    fault(
        fn() => $sessions->read($request, $first["chat_id"]),
        "session_expired",
    );
    $next = $sessions->send($request, [
        "client_message_id" => (string) Str::uuid(),
        "message" => "mới",
    ]);
    yes($next["chat_id"] !== $first["chat_id"]);
});
test(
    "Multiple guides require confirmed selection before dose calculation",
    function () use ($calculator, $calcArgs, $context) {
        $g = (array) DB::table("product_usage_guides")->where("id", 1)->first();
        unset($g["id"]);
        $g["application_method"] = "Cách dùng kiểm thử khác";
        $id = DB::table("product_usage_guides")->insertGetId($g);
        fault(
            fn() => $calculator->calculate($calcArgs, $context),
            "needs_clarification",
        );
        eq(
            $calculator->calculate($calcArgs, $context + ["guide_id" => 1])[
                "amount_min"
            ],
            "50.000000",
        );
        fault(
            fn() => $calculator->calculate(
                $calcArgs,
                $context + ["guide_id" => $id],
            ),
            "no_verified_match",
        );
        DB::table("product_usage_guides")->where("id", $id)->delete();
    },
);
test("Reference list is cleared when user changes crop", function () {
    $t = app(AiTools::class);
    $t->context = ["crop_id" => 1, "purpose_id" => 1];
    $t->lastPackages = [1, 2];
    $t->lastQuery = "old plant";
    $t->run("set_advisory_context", ["patch" => ["crop_id" => 2]]);
    eq($t->lastPackages, []);
    eq($t->lastQuery, "");
});
test("Rate limit applies before a second paid model request", function () {
    $engine = fixtureEngine();
    $s = new AiChatSessions($engine);
    $r = req("limit-session");
    config(["ai.per_minute" => 1]);
    $s->send($r, [
        "client_message_id" => (string) Str::uuid(),
        "message" => "1",
    ]);
    fault(
        fn() => $s->send($r, [
            "client_message_id" => (string) Str::uuid(),
            "message" => "2",
        ]),
        "rate_limited",
    );
    eq($engine->calls, 1);
    config(["ai.per_minute" => 12]);
});
test("Provider registers three chat routes with session middleware", function () use ($app) {
    $provider = new \App\Providers\AiServiceProvider($app);
    $app->instance("env", "testing");
    $app->instance(\Illuminate\Contracts\Console\Kernel::class, new class {
        public function registerCommand($command): void {}
    });
    $provider->boot();
    $routes = collect($app["router"]->getRoutes()->getRoutes())->filter(
        fn ($route) => str_starts_with($route->uri(), "api/v1/ai-"),
    )->values();
    eq($routes->count(), 3);
    yes($routes->every(fn ($route) => in_array('web', $route->middleware(), true)));
    yes($routes->every(fn ($route) => in_array(\App\Http\Middleware\EnsureUserIsActive::class, $route->middleware(), true)));
    eq($routes->first()->uri(), 'api/v1/ai-chat/messages');
});

test(
    "One-tank calculation requires explicit per-tank area basis",
    function () use ($calculator, $calcArgs, $context) {
        fault(
            fn() => $calculator->calculate(
                array_replace($calcArgs, [
                    "target" => "one_tank",
                    "water_l" => "16",
                ]),
                $context,
            ),
            "insufficient_calculation_data",
        );
        $c = $calculator->calculate(
            array_replace($calcArgs, [
                "target" => "one_tank",
                "water_l" => "16",
                "area_scope" => "one_tank",
            ]),
            $context,
        );
        eq($c["amount_min"], "50.000000");
    },
);
function fakeGemini(array $answers, array &$seen): void
{
    fakeHttp(function ($request) use (&$seen, &$answers) {
        $seen[] = $request->data();
        yes(str_ends_with($request->url(), ':generateContent'));
        yes(!isset($request->data()['tools']));
        eq($request->data()['generationConfig']['responseMimeType'], 'application/json');
        if (!$answers) {
            throw new RuntimeException('Unexpected additional Gemini request.');
        }
        $answer = array_shift($answers);

        return Http::response([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [
                    ['thought' => true, 'text' => 'Fixture internal part'],
                    ['text' => is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE)],
                ]],
            ]],
        ]);
    });
}

test('Advisory uses both conditions in MySQL and at most two Gemini requests', function () {
    $seen = [];
    fakeGemini([
        ['intent' => 'product_recommendation', 'crop_id' => 1, 'purpose_id' => 1, 'growth_stage_id' => null],
        ['text' => 'Hướng dẫn của Sản phẩm kiểm thử A (Biến thể kiểm thử A) ghi công dụng Công dụng thử A trên Lúa kiểm thử. Bạn xem cách dùng và nguồn bên dưới nhé.'],
    ], $seen);
    $turn = app(AiChatEngine::class)->answer([], 'Lúa kiểm thử cần Công dụng thử A.', null);
    eq($turn['answer']['status'], 'ok');
    eq(array_column($turn['answer']['cards'], 'package_id'), [1, 2]);
    eq($turn['answer']['cards'][0]['max_quantity_per_order'], 3);
    eq($turn['answer']['cards'][0]['available_to_sell'], 6);
    eq(array_column($turn['answer']['guides'], 'id'), [1]);
    eq(count($seen), 2);
    $given = json_decode($seen[0]['contents'][0]['parts'][0]['text'], true);
    eq(array_column($given['taxonomy']['crop'], 'id'), [1, 2]);
    eq(array_column($given['taxonomy']['purpose'], 'id'), [1, 2]);
    eq(array_column($given['taxonomy']['growth_stage'], 'crop_id'), [1, 2]);
    yes(str_contains($turn['answer']['text'], 'Công dụng thử A'));
    $sources = json_decode($seen[1]['contents'][0]['parts'][0]['text'], true);
    eq($sources['choices'][0]['source'], $turn['answer']['guides'][0]['label_source']);
});

test('No matching guide returns matched null without a second API call', function () {
    $seen = [];
    fakeGemini([['intent' => 'product_recommendation', 'crop_id' => 1, 'purpose_id' => 2]], $seen);
    $result = (new AiChatSessions(app(AiChatEngine::class)))->send(req('sql-miss'), [
        'client_message_id' => (string) Str::uuid(),
        'message' => 'Tìm cho Lúa kiểm thử theo Công dụng thử B.',
    ]);
    eq($result['status'], 'no_match');
    yes(array_key_exists('matched', $result));
    eq($result['matched'], null);
    eq($result['message']['cards'], []);
    eq(count($seen), 1);
});

test('Exact SKU lookup needs neither a crop nor a second model request', function () {
    $seen = [];
    fakeGemini([['intent' => 'product_search', 'queries' => ['TEST-A-50']]], $seen);
    $result = app(AiChatEngine::class)->answer([], 'TEST-A-50 giá bao nhiêu?', null);
    eq(array_column($result['answer']['cards'], 'package_id'), [2]);
    eq(count($seen), 1);
    eq($result['context'], []);
});

test('Wildcard-looking search is a literal search', function () use ($catalog) {
    eq($catalog->search('%')['status'], 'no_match');
});

test('Ambiguous alias needs a choice even if model guessed an ID', function () {
    $seen = [];
    fakeGemini([[
        'intent' => 'product_recommendation', 'crop_id' => 1, 'crop_term' => 'bắp-test',
        'purpose_id' => 1,
    ]], $seen);
    $engine = app(AiChatEngine::class);
    $turn = $engine->answer([], 'bắp-test với Công dụng thử A', null);
    eq($turn['answer']['status'], 'needs_clarification');
    eq($turn['answer']['cards'], []);
    eq(array_column($turn['answer']['options'], 'id'), [1, 2]);
    yes(!isset($turn['context']['crop_id']));

    $seen = [];
    fakeGemini([], $seen);
    $next = $engine->answer($turn, 'Bắp kiểm thử', [
        'token' => $turn['answer']['options'][1]['token'],
    ]);
    eq($next['answer']['status'], 'no_match');
    eq($next['context']['crop_id'], 2);
    eq(count($seen), 0);
});

test('An inferred purpose without an exact catalog term asks for confirmation', function () {
    $seen = [];
    fakeGemini([[
        'intent' => 'product_recommendation', 'crop_id' => 1,
        'purpose_id' => 1, 'purpose_term' => 'cụm từ chưa có trong danh mục',
    ]], $seen);
    $turn = app(AiChatEngine::class)->answer([], 'Lúa kiểm thử cần cụm từ chưa có trong danh mục.', null);
    eq($turn['answer']['status'], 'needs_clarification');
    eq($turn['answer']['options'][0]['kind'], 'purpose');
    eq($turn['answer']['cards'], []);
});

test('Mentioning two distinct purposes needs selection even if the model returns the longer one', function () {
    DB::beginTransaction();
    try {
        DB::table('product_purposes')->where('id', 2)->update(['name' => 'Công dụng thử B dài hơn']);
        $seen = [];
        fakeGemini([[
            'intent' => 'product_recommendation', 'crop_id' => 1, 'purpose_id' => 2,
            'purpose_term' => 'Công dụng thử B dài hơn',
        ]], $seen);
        $turn = app(AiChatEngine::class)->answer([], 'Lúa kiểm thử nên dùng Công dụng thử A hay Công dụng thử B dài hơn?', null);
        eq($turn['answer']['status'], 'needs_clarification');
        eq(array_column($turn['answer']['options'], 'id'), [2, 1]);
        eq($turn['answer']['cards'], []);
        eq(count($seen), 1);
    } finally {
        DB::rollBack();
    }
});

test('The stage catalog uses the crop named in the question', function () {
    $seen = [];
    fakeGemini([['intent' => 'catalog_options', 'kind' => 'growth_stage', 'crop_id' => 1]], $seen);
    $turn = app(AiChatEngine::class)->answer([], 'Có những giai đoạn gì của Lúa kiểm thử?', null);
    eq($turn['context']['crop_id'], 1);
    eq(array_column($turn['answer']['options'], 'id'), [1]);
    eq($turn['answer']['options'][0]['kind'], 'growth_stage');
    eq(count($seen), 1);
});

test('A foreign stage or a nonexistent ID cannot become a filter', function () {
    $seen = [];
    fakeGemini([[
        'intent' => 'product_recommendation', 'crop_id' => 1, 'purpose_id' => 1,
        'growth_stage_id' => 2, 'growth_stage_term' => 'Giai đoạn thử 2',
    ]], $seen);
    $turn = app(AiChatEngine::class)->answer([], 'Lúa kiểm thử, Công dụng thử A, Giai đoạn thử 2', null);
    eq($turn['answer']['status'], 'needs_clarification');
    eq(array_column($turn['answer']['options'], 'id'), [1]);
    yes(!isset($turn['context']['growth_stage_id']));
    eq($turn['answer']['cards'], []);
});

test('Stage-specific guides are candidates with two fields and verified after selection', function () {
    DB::beginTransaction();
    try {
        DB::table('product_usage_guides')->where('id', 1)->update(['growth_stage_scope' => 'specific']);
        DB::table('product_usage_guide_growth_stages')->insert(['guide_id' => 1, 'growth_stage_id' => 1, 'crop_id' => 1]);
        $seen = [];
        fakeGemini([['intent' => 'product_recommendation', 'crop_id' => 1, 'purpose_id' => 1]], $seen);
        $engine = app(AiChatEngine::class);
        $result = $engine->answer([], 'Lúa kiểm thử cần Công dụng thử A', null);
        eq($result['answer']['status'], 'needs_clarification');
        eq(array_column($result['answer']['cards'], 'package_id'), [1, 2]);
        eq($result['answer']['guides'], []);
        eq($result['answer']['options'][0]['kind'], 'growth_stage');

        $seen = [];
        fakeGemini([['text' => 'Mô hình không được tự thêm thông tin vào câu tóm tắt.']], $seen);
        $next = $engine->answer($result, 'Giai đoạn thử 1', ['token' => $result['answer']['options'][0]['token']]);
        eq($next['answer']['status'], 'ok');
        eq($next['context']['growth_stage_id'], 1);
        eq(array_column($next['answer']['guides'], 'id'), [1]);
        yes(!str_contains($next['answer']['text'], 'Mô hình'));
        eq(count($seen), 1);
    } finally {
        DB::rollBack();
    }
});

test('Ordinal is preserved through changing crops and choosing the missing purpose', function () {
    $seen = [];
    fakeGemini([['intent' => 'quantity', 'crop_id' => 1, 'ordinals' => [2], 'area_m2' => '2000']], $seen);
    $engine = app(AiChatEngine::class);
    $result = $engine->answer([
        'context' => ['crop_id' => 2, 'growth_stage_id' => 2],
        'last_packages' => [3, 1],
    ], 'Tính loại thứ hai cho Lúa kiểm thử, 2000 m².', null);
    eq($result['answer']['status'], 'needs_clarification');
    yes(!isset($result['context']['growth_stage_id']));
    eq($result['pending_plan']['reference_ids'], [1]);

    $seen = [];
    fakeGemini([], $seen);
    $next = $engine->answer($result, 'Công dụng thử A', ['token' => $result['answer']['options'][0]['token']]);
    eq($next['answer']['status'], 'ok');
    eq($next['answer']['calculations'][0]['package']['package_id'], 1);
    eq($next['answer']['calculations'][0]['packages_min'], '1');
    eq(count($seen), 0);
});

test('Compare resolves real SKU values and preserves displayed order', function () {
    $seen = [];
    fakeGemini([['intent' => 'compare', 'queries' => ['TEST-A-50', 'TEST-A-100']]], $seen);
    $turn = app(AiChatEngine::class)->answer([], 'So sánh TEST-A-50 và TEST-A-100', null);
    eq(array_column($turn['answer']['comparison'], 'package_id'), [2, 1]);
    eq($turn['last_packages'], [2, 1]);
    eq(count($seen), 1);
});

test('An admin change is read from MySQL in the next reply', function () {
    DB::beginTransaction();
    try {
        DB::table('product_purposes')->where('id', 1)->update([
            'name' => 'Công dụng vừa sửa',
            'aliases' => json_encode(['alias-tức-thời']),
        ]);
        $seen = [];
        fakeGemini([
            ['intent' => 'product_recommendation', 'crop_id' => 1, 'purpose_id' => 1, 'purpose_term' => 'alias-tức-thời'],
            ['text' => 'Hướng dẫn của Sản phẩm kiểm thử A (Biến thể kiểm thử A) ghi công dụng Công dụng vừa sửa trên Lúa kiểm thử. Bạn xem cách dùng và nguồn bên dưới nhé.'],
        ], $seen);
        $turn = app(AiChatEngine::class)->answer([], 'Lúa kiểm thử cần alias-tức-thời', null);
        eq($turn['answer']['guides'][0]['purpose'], 'Công dụng vừa sửa');
        yes(str_contains($turn['answer']['text'], 'Công dụng vừa sửa'));
    } finally {
        DB::rollBack();
    }
});

test('Malformed Gemini JSON does not become no match', function () {
    $seen = [];
    fakeGemini(['{"intent":broken}'], $seen);
    fault(fn () => app(AiChatEngine::class)->answer([], 'kiểm thử phản hồi sai', null), 'service_unavailable');
    eq(count($seen), 1);
});

test('Gemini timeout returns an explicit service failure', function () {
    fakeHttp(fn () => throw new \Illuminate\Http\Client\ConnectionException('fixture simulated timeout'));
    fault(fn () => app(AiChatEngine::class)->answer([], 'kiểm thử ngắt kết nối', null), 'service_unavailable');
});

test('SQL failure is a 503, not a no match reply', function () {
    $engine = new class extends AiChatEngine {
        public function __construct() {}
        public function answer(array $state, string $message, ?array $selected): array
        {
            return DB::table('missing_fixture_table')->first();
        }
    };
    $request = req('failed-sql');
    $request->merge(['client_message_id' => (string) Str::uuid(), 'message' => 'kiểm thử lỗi SQL']);
    $response = (new \App\Http\Controllers\Client\V1\AiChatController(new AiChatSessions($engine)))->store($request);
    eq($response->getStatusCode(), 503);
    eq($response->getData(true)['status'], 'service_unavailable');
});

$failed = array_values(array_filter($results, fn($r) => !$r["passed"]));
echo json_encode(
    [
        "tests" => count($results),
        "passed" => count($results) - count($failed),
        "assertions" => $assertions,
        "failed" => $failed,
    ],
    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
) . "\n";
exit($failed ? 1 : 0);