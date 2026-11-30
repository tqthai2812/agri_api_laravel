<?php

namespace App\Services\Ai;

use App\Services\FarmUtilityService;
use App\Support\ProductStockQuery;
use Illuminate\Support\Facades\DB;

class AiCatalog
{
    public function __construct(private FarmUtilityService $farm) {}

    public function taxonomy(): array
    {
        $crops = DB::table('crops')->where('is_active', true)->orderBy('id')
            ->get(['id', 'name', 'slug', 'aliases']);
        $purposes = DB::table('product_purposes')->where('is_active', true)->orderBy('id')
            ->get(['id', 'name', 'slug', 'aliases', 'description']);
        $stages = DB::table('crop_growth_stages as stage')
            ->join('crops as crop', 'crop.id', '=', 'stage.crop_id')
            ->where('stage.is_active', true)->where('crop.is_active', true)
            ->orderBy('stage.crop_id')->orderBy('stage.sort_order')->orderBy('stage.id')
            ->get(['stage.id', 'stage.name', 'stage.slug', 'stage.aliases', 'stage.description', 'stage.crop_id']);
        $categories = DB::table('categories')->orderBy('id')->get(['id', 'category_name as name']);

        $taxonomy = [];
        foreach (['crop' => $crops, 'purpose' => $purposes, 'growth_stage' => $stages, 'category' => $categories] as $kind => $rows) {
            $taxonomy[$kind] = $rows->map(function ($row) use ($kind) {
                $item = ['id' => (int) $row->id, 'kind' => $kind, 'name' => $row->name];
                if (isset($row->slug)) {
                    $item['slug'] = $row->slug;
                    $item['aliases'] = array_values(array_filter(
                        (array) json_decode($row->aliases ?? '[]', true),
                        'is_string',
                    ));
                }
                if (isset($row->description)) {
                    $item['description'] = $this->text($row->description, 500);
                }
                if (isset($row->crop_id)) {
                    $item['crop_id'] = (int) $row->crop_id;
                }

                return $item;
            })->all();
        }

        return $taxonomy;
    }

    public function options(
        string $kind,
        string $search = "",
        ?int $cropId = null,
    ): array {
        $tables = [
            "crop" => "crops",
            "purpose" => "product_purposes",
            "growth_stage" => "crop_growth_stages",
            "category" => "categories",
        ];
        if (!isset($tables[$kind])) {
            throw new AiFault("invalid_input", "Loại lựa chọn chưa hợp lệ.");
        }
        if ($kind === "growth_stage" && !$cropId) {
            throw new AiFault(
                "needs_clarification",
                "Bạn muốn xem giai đoạn của cây nào?",
            );
        }
        $table = $tables[$kind];
        $name = $kind === "category" ? "category_name" : "name";
        $q = DB::table($table);
        if ($kind !== "category") {
            $q->where("is_active", true);
        }
        if ($kind === "growth_stage") {
            $q->where("crop_id", $cropId);
        }
        if (trim($search) !== "") {
            $q->where(function ($q) use ($search, $kind, $name) {
                $q->where($name, "like", "%" . trim($search) . "%");
                if ($kind !== "category") {
                    $q->orWhereJsonContains("aliases", trim($search));
                }
            });
        }
        // Tất cả kết quả alias mơ hồ đều được trả; model phải hỏi khách xác nhận.
        return $q
            ->orderBy("id")
            ->limit(40)
            ->get()
            ->map(
                fn($r) => [
                    "id" => (int) $r->id,
                    "name" => $r->$name,
                    "kind" => $kind,
                    "crop_id" => $r->crop_id ?? null,
                ],
            )
            ->all();
    }

    public function mergeContext(array $current, array $patch): array
    {
        $allowed = [
            "crop_id",
            "purpose_id",
            "growth_stage_id",
            "category_id",
            "unit_type",
            "max_price",
            "budget_scope",
            "guide_id",
        ];
        if (array_diff(array_keys($patch), $allowed)) {
            throw new AiFault(
                "invalid_input",
                "Điều kiện tư vấn không hợp lệ.",
            );
        }
        foreach (["crop_id", "purpose_id", "growth_stage_id"] as $k) {
            if (
                array_key_exists($k, $patch) &&
                ($patch[$k] ?? null) !== ($current[$k] ?? null)
            ) {
                unset($current["guide_id"]);
                break;
            }
        }
        if (
            array_key_exists("crop_id", $patch) &&
            ($patch["crop_id"] ?? null) !== ($current["crop_id"] ?? null)
        ) {
            unset($current["growth_stage_id"]);
        }
        foreach ($patch as $key => $value) {
            if ($value === null || $value === "") {
                unset($current[$key]);
                continue;
            }
            if (
                in_array(
                    $key,
                    [
                        "crop_id",
                        "purpose_id",
                        "growth_stage_id",
                        "category_id",
                        "guide_id",
                    ],
                    true,
                )
            ) {
                if (!is_int($value) || $value < 1) {
                    throw new AiFault(
                        "invalid_input",
                        "Mã danh mục không hợp lệ.",
                    );
                }
                $kind = [
                    "crop_id" => "crop",
                    "purpose_id" => "purpose",
                    "growth_stage_id" => "growth_stage",
                    "category_id" => "category",
                    "guide_id" => "guide",
                ][$key];
                $table = [
                    "crop" => "crops",
                    "purpose" => "product_purposes",
                    "growth_stage" => "crop_growth_stages",
                    "category" => "categories",
                    "guide" => "product_usage_guides",
                ][$kind];
                $q = DB::table($table)->where("id", $value);
                if ($kind !== "category") {
                    $q->where("is_active", true);
                }
                if ($kind === "growth_stage") {
                    $q->where(
                        "crop_id",
                        $patch["crop_id"] ?? ($current["crop_id"] ?? 0),
                    );
                }
                if (!$q->exists()) {
                    throw new AiFault(
                        "no_catalog_match",
                        "Lựa chọn đã thay đổi hoặc không thuộc cây đang chọn.",
                    );
                }
            } elseif (
                $key === "unit_type" &&
                !in_array($value, ["liquid", "solid", "any"], true)
            ) {
                throw new AiFault("invalid_input", "Nhóm đơn vị không hợp lệ.");
            } elseif (
                $key === "budget_scope" &&
                !in_array($value, ["per_package", "total", "unclear"], true)
            ) {
                throw new AiFault(
                    "invalid_input",
                    "Phạm vi ngân sách không hợp lệ.",
                );
            } elseif ($key === "max_price") {
                \App\Support\AiDecimal::scaled($value);
            }
            $current[$key] = $value;
        }
        if (
            isset($current["max_price"]) &&
            ($current["budget_scope"] ?? "unclear") !== "per_package"
        ) {
            // Không tự hiểu "200 nghìn" thành giá mỗi chai.
            $current["budget_scope"] = $current["budget_scope"] ?? "unclear";
        }
        return $current;
    }

    public function guides(array $context = [])
    {
        $q = $this->candidateGuides($context);
        // Nếu khách chưa xác nhận giai đoạn, chỉ có phạm vi nguồn xác nhận "all" là đủ cơ sở đề nghị sử dụng.
        if (
            !empty($context["advisory"]) &&
            empty($context["growth_stage_id"])
        ) {
            $q->where("growth_stage_scope", "all");
        }
        return $q;
    }

    public function candidateGuides(array $context)
    {
        return $this->farm->filterGuides($this->farm->guideQuery(true), $context);
    }

    public function stageOptions(array $context, array $variantIds, array $taxonomy): array
    {
        $guideIds = $this->candidateGuides($context)
            ->whereIn('variant_id', $variantIds)
            ->where('growth_stage_scope', 'specific')
            ->select('product_usage_guides.id');
        $stageIds = DB::table('product_usage_guide_growth_stages')
            ->whereIn('guide_id', $guideIds)
            ->distinct()->pluck('growth_stage_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_filter(
            $taxonomy['growth_stage'],
            fn ($stage) => in_array($stage['id'], $stageIds, true),
        ));
    }

    public function guide(int $id, array $context = []): ?array
    {
        $g = $this->guides($context)->find($id);
        if (
            !$g ||
            !$g->crop ||
            !$g->purpose ||
            !$g->variant ||
            !$g->variant->product
        ) {
            return null;
        }
        return [
            "id" => (int) $g->id,
            "variant_id" => (int) $g->variant_id,
            "product_id" => (int) $g->variant->product_id,
            "product_name" => $g->variant->product->product_name,
            "variant_name" => $g->variant->variant_name,
            "crop_id" => (int) $g->crop_id,
            "crop" => $g->crop->name,
            "purpose_id" => (int) $g->purpose_id,
            "purpose" => $g->purpose->name,
            "growth_stage_scope" => $g->growth_stage_scope,
            "growth_stages" => $g->growthStages
                ->map(fn($s) => ["id" => $s->id, "name" => $s->name])
                ->all(),
            "application_method" => $g->application_method,
            "dose_unit" => $g->dose_unit,
            "dose_per_ha_min" => $g->dose_per_ha_min,
            "dose_per_ha_max" => $g->dose_per_ha_max,
            "dose_per_liter_min" => $g->dose_per_liter_min,
            "dose_per_liter_max" => $g->dose_per_liter_max,
            "water_l_per_ha_min" => $g->water_l_per_ha_min,
            "water_l_per_ha_max" => $g->water_l_per_ha_max,
            "pre_harvest_days" => $g->pre_harvest_days,
            "instructions" => $this->text($g->instructions, 65535),
            "safety_warning" => $this->text($g->safety_warning, 65535),
            "label_source" => $g->label_source,
        ];
    }

    public function packages(array $context = [])
    {
        $q = ProductStockQuery::packages()
            ->join(
                "product_variants as av",
                "av.id",
                "=",
                "product_packages.variant_id",
            )
            ->join("products as ap", "ap.id", "=", "av.product_id")
            ->where("ap.is_show", true)
            ->addSelect(
                "ap.id as product_id",
                "ap.product_name",
                "ap.brand",
                "ap.description",
                "ap.usage_instructions",
                "ap.safety_warning",
                "av.variant_name",
            );
        if (!empty($context["category_id"])) {
            $q->where("ap.category_id", $context["category_id"]);
        }
        if (isset($context['product_id'])) {
            $q->where('ap.id', $context['product_id']);
        }
        if (($context["unit_type"] ?? "any") === "liquid") {
            $q->whereIn("product_packages.unit", ["ml", "l"]);
        }
        if (($context["unit_type"] ?? "any") === "solid") {
            $q->whereIn("product_packages.unit", ["g", "kg"]);
        }
        if (
            isset($context["max_price"]) &&
            ($context["budget_scope"] ?? "") === "per_package"
        ) {
            $q->where("product_packages.price", "<=", $context["max_price"]);
        }
        if (!empty($context["advisory"])) {
            $guides = $this->candidateGuides($context)->select(
                "product_usage_guides.variant_id",
            );
            $q->whereIn("product_packages.variant_id", $guides);
        }
        if (isset($context['price_below'])) {
            $q->where('product_packages.price', '<', $context['price_below']);
        }
        return $q;
    }

    public function card(int $packageId, array $context = []): ?array
    {
        $p = $this->packages($context)
            ->where("product_packages.id", $packageId)
            ->first();
        if (!$p) {
            return null;
        }
        $image = DB::table("product_images")
            ->where("product_id", $p->product_id)
            ->orderByDesc("is_primary")
            ->orderBy("sort_order")
            ->orderBy("id")
            ->value("image_url");
        if ($image && !preg_match("~^https?://~i", $image)) {
            $image = asset("storage/" . ltrim($image, "/"));
        }
        $image = $image && preg_match("~^https?://~i", $image) ? $image : null;
        $verifiedForUse = !empty($context['advisory']) &&
            $this->guides($context)->where('variant_id', $p->variant_id)->exists();

        return [
            "package_id" => (int) $p->id,
            "product_id" => (int) $p->product_id,
            "variant_id" => (int) $p->variant_id,
            "name" => $p->product_name,
            "variant" => $p->variant_name,
            "sku" => $p->sku,
            "size" => (string) $p->size,
            "unit" => $p->unit,
            "price" => (string) $p->price,
            "available_to_sell" => (int) $p->available_to_sell,
            "max_quantity_per_order" => $p->max_quantity_per_order,
            "image" => $image,
            "brand" => $p->brand,
            "description" => $this->text($p->description, 2500),
            "usage_instructions" => $this->text($p->usage_instructions, 1800),
            "safety_warning" => $this->text($p->safety_warning, 1500),
            "reason" => match (true) {
                $verifiedForUse => 'Có hướng dẫn theo điều kiện đang chọn.',
                !empty($context['advisory']) => 'Khớp cây và công dụng. Cần đối chiếu giai đoạn trên nhãn trước khi dùng.',
                default => 'Thông tin hiện tại của cửa hàng.',
            },
        ];
    }

    public function search(string $term, array $context = [], string $mode = 'keyword'): array
    {
        if (isset($context['max_price']) && ($context['budget_scope'] ?? '') !== 'per_package') {
            return [
                'status' => 'needs_clarification',
                'message' => ($context['budget_scope'] ?? '') === 'total'
                    ? 'Để tính theo tổng ngân sách, bạn chọn quy cách và cho mình biết diện tích hoặc lượng nước cần dùng nhé.'
                    : 'Ngân sách này cho mỗi quy cách hay tổng tiền cần mua?',
                'cards' => [],
            ];
        }

        $query = $this->packages($context);
        $term = trim($term);
        if ($term !== '') {
            $exactSku = (clone $query)->where('product_packages.sku', $term);
            if ($exactSku->exists()) {
                $query = $exactSku;
            } else {
                $escaped = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $like = '%'.preg_replace('/\s+/u', '%', $escaped).'%';
                $query->where(function ($products) use ($like) {
                    $products->whereRaw("ap.product_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("av.variant_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("ap.brand LIKE ? ESCAPE '!'", [$like]);
                });
            }
        }

        $listed = clone $query;
        if ($mode === 'cheaper') {
            $listed->orderBy('product_packages.price');
        }
        $ids = $listed->orderBy('product_packages.id')->limit(6)->pluck('product_packages.id');
        $cards = [];
        foreach ($ids as $id) {
            if ($card = $this->card((int) $id, $context)) {
                $cards[] = $card;
            }
        }
        if (!$cards) {
            return [
                'status' => 'no_match',
                'cards' => [],
                'message' => 'Cửa hàng chưa có sản phẩm phù hợp với điều kiện bạn chọn.',
            ];
        }

        $available = collect($cards)->contains(fn ($card) => $card['available_to_sell'] > 0);
        if (!$available) {
            $available = DB::query()->fromSub($query->toBase(), 'matching_stock')
                ->where('available_to_sell', '>', 0)->exists();
        }

        return [
            'status' => $available ? 'ok' : 'out_of_stock',
            'cards' => $cards,
        ];
    }

    public function text(?string $value, int $limit): string
    {
        return mb_substr(
            trim(
                preg_replace(
                    "/\s+/u",
                    " ",
                    html_entity_decode(
                        strip_tags($value ?? ""),
                        ENT_QUOTES | ENT_HTML5,
                        "UTF-8",
                    ),
                ),
            ),
            0,
            $limit,
        );
    }
}