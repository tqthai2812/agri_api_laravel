<?php

namespace App\Services;

use App\Contracts\Repositories\CartRepositoryInterface;
use App\Contracts\Services\CheckoutServiceInterface;
use App\Contracts\Services\LocationServiceInterface;
use App\Contracts\Services\OrderStockServiceInterface;
use App\Http\Resources\CartResource;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ShippingAddressResource;
use App\Models\DeliveryMethod;
use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderHistory;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ShippingAddress;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\OrderMoney;
use App\Support\OrderRelations;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CheckoutService implements CheckoutServiceInterface
{
    public function __construct(
        protected CartRepositoryInterface $cartRepository,
        protected OrderStockServiceInterface $stockService,
        protected LocationServiceInterface $locationService,
        protected VnpayService $vnpay,
        protected CheckoutLotDiscountService $lotDiscount,
        protected VoucherAvailabilityService $voucherAvailability
    ) {}
    public function options(User $user): array
    {
        $addresses = ShippingAddress::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();
        $methods = DeliveryMethod::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();
        return [
            'addresses' => ShippingAddressResource::collection($addresses),
            'delivery_methods' => $methods->map(fn($method) => [
                'id' => $method->id,
                'name' => $method->name,
                'description' => $method->description,
                'base_price' => (float) $method->base_price,
                'min_order_amount' => (float) $method->min_order_amount,
                'region' => $method->region,
                'is_default' => (bool) $method->is_default,
                'requires_address_validation' => true,
            ])->values(),
            'payment_methods' => [
                [
                    'value' => 'COD',
                    'label' => 'Thanh toán khi nhận hàng',
                    'description' => 'Thanh toán khi nhận hàng.',
                    'enabled' => true,
                ],
                [
                    'value' => 'VNPAY',
                    'label' => 'VNPay',
                    'description' => 'Thanh toán qua VNPAY Sandbox trong 15 phút.',
                    'enabled' => $this->vnpay->enabled(),
                ],
            ],
        ];
    }
    public function preview(User $user, array $data): array
    {
        if (isset($data['voucher_page'])) {
            return ['vouchers' => $this->voucherPage($user, $data)];
        }

        $summary = $this->buildSummary($user, $data, false);
        return $summary['public'];
    }

    private function voucherPage(User $user, array $data): LengthAwarePaginator
    {
        $filters = $data['voucher_page'];

        try {
            $context = $this->checkoutContext($user, $data, false);
        } catch (ValidationException $exception) {
            $reason = self::validationReason($exception);
            return $this->voucherAvailability->wallet($filters, static fn() => $reason);
        }

        $items = $context['items'];
        $subtotal = $context['subtotal_cents'];
        $delivery = $context['delivery'];
        $method = $data['payment_method'] ?? 'COD';
        $inventory = null;

        return $this->voucherAvailability->wallet(
            $filters,
            function (Discount $discount) use ($user, $items, $subtotal, $delivery, $method, &$inventory): ?string {
                try {
                    if ($inventory === null && $discount->discount_scope === 'lot') {
                        $inventory = $this->lotDiscount->previewInventory($items);
                    }

                    $quote = $this->quoteDiscount($user, $discount, $items, $subtotal, false, $method, $inventory);
                    $net = $subtotal - $quote['cents'];
                    $this->assertDeliveryMinimum($delivery, $net);
                    OrderMoney::assertOrderAmount(
                        OrderMoney::add($net, OrderMoney::cents($delivery->base_price))
                    );
                    return null;
                } catch (ValidationException $exception) {
                    return self::validationReason($exception);
                }
            }
        );
    }

    private static function validationReason(ValidationException $exception): string
    {
        return array_values($exception->errors())[0][0] ?? $exception->getMessage();
    }

    public function checkout(User $user, array $data): array
    {
        $method = $data['payment_method'] ?? '';
        if (!in_array($method, ['COD', 'VNPAY'], true)) {
            $this->fail('payment_method', 'Phương thức thanh toán không hợp lệ.');
        }
        if ($method === 'VNPAY' && !$this->vnpay->enabled()) {
            $this->fail('payment_method', 'VNPAY chưa được kích hoạt.');
        }
        return DB::transaction(function () use ($user, $data, $method) {
            $summary = $this->buildSummary($user, $data, true);
            $public = $summary['public'];
            if (!hash_equals($public['checkout_quote'], $data['checkout_quote'] ?? '')) {
                $this->fail('checkout_quote', 'Thông tin đơn hàng đã thay đổi. Vui lòng kiểm tra và xác nhận lại.');
            }
            if ($public['payment_error'] !== null) {
                $this->fail('payment_method', $public['payment_error']);
            }

            $order = Order::create([
                'user_id' => $user->id,
                'note' => $data['note'] ?? null,
                'delivery_id' => $summary['delivery']->id,
                'discount_id' => $summary['discount']?->id,
                'discount_amount' => OrderMoney::decimal(
                    $summary['discount_cents']
                ),
                'delivery_cost' => OrderMoney::decimal(
                    $summary['delivery_cents']
                ),
                'total_quantity' => $public['total_quantity'],
                'total_payment' => OrderMoney::decimal(
                    $summary['total_cents']
                ),
                'payment_method' => $method,
                'order_status' => 'pending',
                'completed_at' => null,
            ]);
            if ($method === 'VNPAY') {
                $order->forceFill([
                    'payment_expires_at' => $order->created_at->copy()->startOfSecond()->addMinutes(config('vnpay.timeout_minutes', 15)),
                ])->save();
            }
            OrderAddress::create([
                'order_id' => $order->id,
                ...$summary['address'],
            ]);
            $allocated = 0;
            $cumulativeBase = 0;
            $discountedQuantities = [];
            foreach ($summary['items'] as $item) {
                $package = $item->package;
                $gross = OrderMoney::multiply(
                    OrderMoney::cents($package->price),
                    (int) $item->quantity
                );
                $cumulativeBase += $summary['discount_bases'][(int) $item->id];
                // Phân bổ theo tổng lũy kế để tổng các dòng khớp tuyệt đối.
                $target = OrderMoney::proportional(
                    $summary['discount_cents'],
                    $cumulativeBase,
                    $summary['discount_base_cents']
                );
                $lineDiscount = $target - $allocated;
                $allocated = $target;
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'package_id' => $package->id,
                    'quantity' => (int) $item->quantity,
                    'price' => $package->price,
                    'product_name' => $package->variant->product->product_name,
                    'variant_name' => $package->variant->variant_name,
                    'sku' => $package->sku,
                    'size' => $package->size,
                    'unit' => $package->unit,
                    'discount_amount' => OrderMoney::decimal($lineDiscount),
                    'net_sales_amount' => OrderMoney::decimal(
                        $gross - $lineDiscount
                    ),
                    'cost_total' => null,
                ]);
                $discountedQuantities[(int) $orderItem->id] = $summary['discount_quantities'][(int) $item->id] ?? 0;
            }
            $this->stockService->reserve($order);
            if ($summary['discount']?->discount_scope === 'lot') {
                $this->lotDiscount->mark($order, $summary['discount'], $discountedQuantities);
            }
            $redirect = null;
            if ($method === 'VNPAY') {
                StockReservation::whereIn('order_item_id', $order->items()->select('id'))
                    ->update(['expires_at' => $order->payment_expires_at]);
                $redirect = $this->vnpay->createAttempt(
                    $order,
                    (string) ($data['_client_ip'] ?? '127.0.0.1')
                )->payment_url;
            } else {
                Payment::create([
                    'order_id' => $order->id,
                    'payment_method' => 'COD',
                    'amount' => $order->total_payment,
                    'status' => 'pending',
                ]);
            }
            OrderHistory::create([
                'order_id' => $order->id,
                'order_status' => 'pending',
                'note' => 'Khách hàng đặt đơn.',
                'created_by' => $user->id,
            ]);
            if ($summary['discount']) {
                $summary['discount']->increment('used_count');
            }
            $deleted = $this->cartRepository->deleteItemsByIds(
                $summary['cart'],
                $summary['ids']
            );
            if ($deleted !== count($summary['ids'])) {
                $this->fail(
                    'cart_item_ids',
                    'Giỏ hàng đã thay đổi. Vui lòng tải lại.'
                );
            }
            $order->load(OrderRelations::detail())->loadCount('items');
            return [
                'order' => new OrderResource($order),
                'payment_redirect_url' => $redirect,
            ];
        }, 3);
    }
    private function checkoutContext(
        User $user,
        array $data,
        bool $lock
    ): array {
        $ids = array_values(array_unique(array_map(
            'intval',
            $data['cart_item_ids'] ?? []
        )));
        if (!$ids) {
            $this->fail(
                'cart_item_ids',
                'Vui lòng chọn dòng hàng.'
            );
        }
        if (count($ids) > CartService::MAX_CHECKOUT_ITEMS) {
            $this->fail(
                'cart_item_ids',
                'Mỗi đơn hàng được chọn tối đa ' . CartService::MAX_CHECKOUT_ITEMS . ' dòng hàng.'
            );
        }
        $cart = $lock
            ? $this->cartRepository->lockCart($user->id)
            : $this->cartRepository->getOrCreateCart($user->id);
        $items = $this->cartRepository->selectedItemsForUser(
            $user->id,
            $ids,
            $lock
        );
        if ($items->count() !== count($ids)) {
            $this->fail(
                'cart_item_ids',
                'Một số dòng hàng không còn trong giỏ của bạn.'
            );
        }
        // Creation order determines order_item IDs; keep FEFO splitting identical in preview and reserve.
        $items = $items->sortBy([['package_id', 'asc'], ['id', 'asc']])->values();
        $packages = $this->stockService->availability(
            $items->pluck('package_id')->all(),
            $lock
        );
        $subtotal = 0;
        $totalQuantity = 0;
        foreach ($items->groupBy('package_id') as $packageId => $group) {
            $package = $packages->get($packageId);
            $quantity = (int) $group->sum('quantity');
            if (
                !$package
                || !$package->variant?->product
                || !$package->variant->product->is_show
            ) {
                $this->fail(
                    'cart_item_ids',
                    'Có sản phẩm đã ngừng kinh doanh.'
                );
            }
            if ($quantity > (int) $package->available_to_sell) {
                $this->fail(
                    'cart_item_ids',
                    "SKU {$package->sku} không đủ hàng có thể bán."
                );
            }
            $limit = (int) $package->max_quantity_per_order;
            if ($limit < 1) {
                $this->fail(
                    'cart_item_ids',
                    "SKU {$package->sku} chưa có giới hạn đặt hàng hợp lệ."
                );
            }
            if ($quantity > $limit) {
                $this->fail(
                    'cart_item_ids',
                    "SKU {$package->sku} được đặt tối đa {$limit} sản phẩm mỗi đơn. Vui lòng giảm số lượng trong giỏ."
                );
            }
        }
        foreach ($items as $item) {
            $quantity = (int) $item->quantity;
            if ($quantity < 1) {
                $this->fail(
                    'cart_item_ids',
                    'Số lượng dòng hàng không hợp lệ.'
                );
            }
            $package = $packages->get($item->package_id);
            $item->setRelation('package', $package);
            $subtotal = OrderMoney::add(
                $subtotal,
                OrderMoney::multiply(
                    OrderMoney::cents($package->price),
                    $quantity
                )
            );
            $totalQuantity += $quantity;
            if ($totalQuantity > 2147483647) {
                $this->fail(
                    'cart_item_ids',
                    'Tổng số lượng vượt giới hạn.'
                );
            }
        }
        OrderMoney::assertOrderAmount($subtotal);
        $address = $this->resolveAddress($user, $data, $lock);
        $deliveryQuery = DeliveryMethod::query()
            ->whereKey($data['delivery_id'])
            ->where('is_active', true);
        if ($lock) {
            $deliveryQuery->sharedLock();
        }
        $delivery = $deliveryQuery->first();
        if (!$delivery) {
            $this->fail(
                'delivery_id',
                'Phương thức giao hàng không hợp lệ.'
            );
        }
        $this->assertRegion($delivery, $address);

        return [
            'cart' => $cart,
            'items' => $items,
            'ids' => $ids,
            'address' => $address,
            'delivery' => $delivery,
            'subtotal_cents' => $subtotal,
            'total_quantity' => $totalQuantity,
        ];
    }

    private function buildSummary(User $user, array $data, bool $lock): array
    {
        [
            'cart' => $cart,
            'items' => $items,
            'ids' => $ids,
            'address' => $address,
            'delivery' => $delivery,
            'subtotal_cents' => $subtotal,
            'total_quantity' => $totalQuantity,
        ] = $this->checkoutContext($user, $data, $lock);

        $method = $data['payment_method'] ?? 'COD';
        $discount = null;
        $discountCents = 0;
        $discountBases = [];
        foreach ($items as $item) $discountBases[(int) $item->id] = OrderMoney::multiply(OrderMoney::cents($item->package->price), (int) $item->quantity);
        $discountBase = $subtotal;
        $discountQuantities = [];
        $discountLotCode = null;
        $discountCode = strtoupper(trim($data['discount_code'] ?? ''));
        if ($discountCode !== '') {
            $query = Discount::query()
                ->where('discount_code', $discountCode);
            if ($lock) {
                $query->lockForUpdate();
            }
            $discount = $query->first();
            if (!$discount) {
                $this->fail(
                    'discount_code',
                    'Mã giảm giá không hợp lệ, đã hết hạn hoặc hết lượt.'
                );
            }

            $quote = $this->quoteDiscount($user, $discount, $items, $subtotal, $lock, $method);
            $discountCents = $quote['cents'];
            $discountBase = $quote['base'];
            if ($quote['lot'] !== null) {
                $discountBases = $quote['lot']['bases'];
                $discountQuantities = $quote['lot']['quantities'];
                $discountLotCode = $quote['lot']['lot_code'];
            }
        }
        $net = $subtotal - $discountCents;
        $this->assertDeliveryMinimum($delivery, $net);
        // Phí cố định theo phương thức.
        // min_order_amount là điều kiện áp dụng, không phải ngưỡng miễn phí.
        $deliveryCents = OrderMoney::cents($delivery->base_price);
        $totalCents = OrderMoney::add($net, $deliveryCents);
        OrderMoney::assertOrderAmount($totalCents);
        $checkoutQuote = hash_hmac('sha256', json_encode([
            'user_id' => (int) $user->id,
            'payment_method' => $method,
            'address' => $address,
            'items' => $items->map(fn($item) => [
                'id' => (int) $item->id,
                'package_id' => (int) $item->package_id,
                'quantity' => (int) $item->quantity,
                'unit_price_cents' => OrderMoney::cents($item->package->price),
                'discount_base_cents' => $discountBases[(int) $item->id],
                'discount_quantity' => $discountQuantities[(int) $item->id] ?? 0,
            ])->all(),
            'delivery_id' => (int) $delivery->id,
            'delivery_cents' => $deliveryCents,
            'discount_id' => $discount?->id,
            'discount_lot_id' => $discount?->lot_id,
            'discount_cents' => $discountCents,
            'total_cents' => $totalCents,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));

        $paymentError = null;
        if ($method === 'VNPAY') {
            $paymentError = $this->vnpay->enabled()
                ? $this->vnpay->amountError($totalCents)
                : 'VNPAY chưa được kích hoạt.';
        }

        $cart->setRelation('items', $items);
        return [
            'cart' => $cart,
            'items' => $items,
            'ids' => $ids,
            'address' => $address,
            'delivery' => $delivery,
            'discount' => $discount,
            'subtotal_cents' => $subtotal,
            'discount_cents' => $discountCents,
            'discount_bases' => $discountBases,
            'discount_base_cents' => $discountBase,
            'discount_quantities' => $discountQuantities,
            'delivery_cents' => $deliveryCents,
            'total_cents' => $totalCents,
            'public' => [
                'checkout_quote' => $checkoutQuote,
                'payment_error' => $paymentError,
                'shipping_address' => $address,
                'cart_item_ids' => $ids,
                'cart_data' => new CartResource($cart),
                'subtotal' => (float) OrderMoney::decimal($subtotal),
                'total_quantity' => $totalQuantity,
                'delivery_method' => [
                    'id' => $delivery->id,
                    'name' => $delivery->name,
                    'description' => $delivery->description,
                    'base_price' => (float) $delivery->base_price,
                    'min_order_amount' => (float) $delivery->min_order_amount,
                    'region' => $delivery->region,
                ],
                'delivery_cost' => (float) OrderMoney::decimal(
                    $deliveryCents
                ),
                'discount' => $discount ? [
                    'id' => $discount->id,
                    'discount_scope' => $discount->discount_scope ?? 'order',
                    'lot_id' => $discount->lot_id,
                    'lot_code' => $discountLotCode,
                    'eligible_quantity' => array_sum($discountQuantities),
                    'eligible_amount' => (float) OrderMoney::decimal($discountBase),
                    'discount_code' => $discount->discount_code,
                    'discount_description' => $discount->discount_description,
                    'discount_percent' => (int) $discount->discount_percent,
                    'max_discount_amount' => (float) $discount->max_discount_amount,
                    'min_order_value' => (float) $discount->min_order_value,
                ] : null,
                'discount_amount' => (float) OrderMoney::decimal(
                    $discountCents
                ),
                'total_payment' => (float) OrderMoney::decimal(
                    $totalCents
                ),
            ],
        ];
    }

    private function quoteDiscount(
        User $user,
        Discount $discount,
        Collection $items,
        int $subtotal,
        bool $lock,
        string $method,
        ?array $inventory = null
    ): array {
        $scope = $discount->discount_scope ?? 'order';
        if (
            !$discount->is_active
            || !in_array($scope, ['order', 'lot'], true)
            || ($scope === 'order' && $discount->lot_id !== null)
            || ($scope === 'lot' && $discount->lot_id === null)
            || ($discount->starts_at !== null && Carbon::parse($discount->starts_at)->isFuture())
            || !$discount->expire_date
            || $discount->expire_date->toDateString() < now()->toDateString()
            || ($discount->user_id !== null && (int) $discount->user_id !== (int) $user->id)
            || ($discount->usage_limit !== null && (int) $discount->used_count >= (int) $discount->usage_limit)
        ) {
            $this->fail('discount_code', 'Mã giảm giá không hợp lệ, đã hết hạn hoặc hết lượt.');
        }

        $percent = (int) $discount->discount_percent;
        if ($percent < 1 || $percent > 100) {
            $this->fail('discount_code', 'Phần trăm giảm giá không hợp lệ.');
        }

        // Mã xả kho tính riêng số lượng sẽ xuất từ lô được gắn với voucher.
        $lot = $scope === 'lot'
            ? $this->lotDiscount->bases($items, $discount, $lock, $inventory)
            : null;
        $base = $lot === null ? $subtotal : array_sum($lot['bases']);
        if ($base < OrderMoney::cents($discount->min_order_value)) {
            $this->fail(
                'discount_code',
                $scope === 'lot'
                    ? 'Chưa đạt mức tiền hàng từ lô áp dụng tối thiểu của mã xả kho.'
                    : 'Chưa đạt mức tiền hàng tối thiểu của mã giảm giá.'
            );
        }

        $maximum = min(OrderMoney::cents($discount->max_discount_amount), $base);
        $scaledDiscount = $base * $percent;
        // VNPAY làm tròn khoản giảm đến đồng, vẫn giữ giới hạn voucher và tiền hàng.
        $discountCents = $method === 'VNPAY'
            ? min(intdiv($scaledDiscount + 5000, 10000), intdiv($maximum, 100)) * 100
            : min(intdiv($scaledDiscount + 50, 100), $maximum);
        return [
            'cents' => $discountCents,
            'base' => $base,
            'lot' => $lot,
        ];
    }

    private function assertDeliveryMinimum(DeliveryMethod $delivery, int $net): void
    {
        if ($net < OrderMoney::cents($delivery->min_order_amount)) {
            $this->fail(
                'delivery_id',
                'Tiền hàng sau giảm giá chưa đạt mức tối thiểu của phương thức giao hàng.'
            );
        }
    }

    private function resolveAddress(
        User $user,
        array $data,
        bool $lock
    ): array {
        $usesSavedAddress = !empty($data['shipping_address_id']);
        if ($usesSavedAddress) {
            $query = ShippingAddress::query()
                ->whereKey($data['shipping_address_id'])
                ->where('user_id', $user->id);
            if ($lock) {
                $query->sharedLock();
            }
            $savedAddress = $query->first();
            if (!$savedAddress) {
                $this->fail(
                    'shipping_address_id',
                    'Địa chỉ nhận hàng không thuộc tài khoản của bạn hoặc đã bị xóa.'
                );
            }
            // Yêu cầu người dùng cập nhật địa chỉ cũ.
            // Không tự suy đoán địa danh mới từ tên quận/huyện cũ.
            if (
                trim((string) $savedAddress->district) !== ''
                || trim((string) $savedAddress->district_id) !== ''
                || trim((string) $savedAddress->province_id) === ''
                || trim((string) $savedAddress->ward_id) === ''
            ) {
                $this->fail(
                    'shipping_address_id',
                    'Vui lòng cập nhật địa chỉ nhận hàng theo tỉnh/thành và phường/xã mới trước khi thanh toán.'
                );
            }
            $source = $savedAddress->only([
                'receiver_name',
                'receiver_phone',
                'province_id',
                'ward_id',
                'address_detail',
            ]);
        } else {
            $source = $data;
            foreach (['district', 'district_id'] as $field) {
                if (
                    isset($source[$field])
                    && $source[$field] !== ''
                ) {
                    $this->fail(
                        $field,
                        'Địa chỉ mới chỉ sử dụng tỉnh/thành và phường/xã.'
                    );
                }
            }
        }
        foreach (
            [
                'receiver_name',
                'receiver_phone',
                'province_id',
                'ward_id',
                'address_detail',
            ] as $field
        ) {
            $value = $source[$field] ?? null;
            if (
                (!is_string($value) && !is_int($value))
                || trim((string) $value) === ''
            ) {
                $this->fail(
                    $usesSavedAddress ? 'shipping_address_id' : $field,
                    'Vui lòng bổ sung đầy đủ thông tin địa chỉ nhận hàng.'
                );
            }
        }
        // Xác minh mã địa danh và quan hệ phường/xã thuộc tỉnh/thành.
        // Tên địa danh được lấy từ danh mục.
        try {
            $location = $this->locationService->resolve(
                trim((string) $source['province_id']),
                trim((string) $source['ward_id'])
            );
        } catch (ValidationException $exception) {
            if ($usesSavedAddress) {
                $this->fail(
                    'shipping_address_id',
                    'Tỉnh/thành hoặc phường/xã của địa chỉ đã lưu không còn hợp lệ. Vui lòng cập nhật địa chỉ.'
                );
            }
            throw $exception;
        }
        return [
            'receiver_name' => trim((string) $source['receiver_name']),
            'receiver_phone' => trim((string) $source['receiver_phone']),
            'province' => $location['province'],
            'province_id' => $location['province_id'],
            'ward' => $location['ward'],
            'ward_id' => $location['ward_id'],
            'district' => null,
            'district_id' => null,
            'address_detail' => trim((string) $source['address_detail']),
        ];
    }
    private function assertRegion(
        DeliveryMethod $method,
        array $address
    ): void {
        // NULL là phương thức không giới hạn vùng.
        if ($method->region === null) {
            return;
        }
        $regions = config('shipping.regions', []);
        $allowed = $regions[$method->region] ?? null;
        $provinceId = $address['province_id'] ?? null;
        if (!is_array($allowed)) {
            $this->fail(
                'delivery_id',
                'Vùng giao hàng chưa được cấu hình.'
            );
        }
        if (
            !$provinceId
            || !in_array(
                (string) $provinceId,
                array_map('strval', $allowed),
                true
            )
        ) {
            $this->fail(
                'delivery_id',
                'Phương thức này không phục vụ địa chỉ đã chọn.'
            );
        }
    }
    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $field => [$message],
        ]);
    }
}