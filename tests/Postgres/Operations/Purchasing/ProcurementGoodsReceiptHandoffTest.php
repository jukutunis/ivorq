<?php

namespace Tests\Postgres\Operations\Purchasing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Foundation\Authorization\Models\Permission;
use Modules\Foundation\Property\Models\Company;
use Modules\Foundation\Property\Models\Property;
use Modules\Foundation\User\Models\User;
use Modules\Operations\Inventory\Models\InventoryLocation;
use Modules\Operations\Inventory\Models\InventoryItem;
use Modules\Operations\Inventory\Models\InventoryCategory;
use Modules\Operations\Inventory\Models\InventoryUnit;
use Modules\Operations\Purchasing\Enums\PurchaseOrderStatusEnum;
use Modules\Operations\Purchasing\Enums\PurchaseRequestStatusEnum;
use Modules\Operations\Purchasing\Models\PurchaseOrder;
use Modules\Operations\Purchasing\Models\PurchaseRequest;
use Modules\Operations\Purchasing\Models\Vendor;
use Modules\Operations\Purchasing\Models\VendorCategory;
use Shared\Services\CurrentPropertyService;
use Tests\Feature\Foundation\Concerns\CreatesFoundationData;
use Tests\PostgresTestCase;

class ProcurementGoodsReceiptHandoffTest extends PostgresTestCase
{
    use CreatesFoundationData, RefreshDatabase;

    private function createActor(Property $property, string $email): User
    {
        $actor = User::create([
            'name' => 'Synthetic receiving actor',
            'email' => $email,
            'password' => 'password',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $actor->properties()->attach($property->id, ['is_default' => true, 'status' => 'active', 'joined_at' => now()]);
        return $actor;
    }

    private function orders(Property $property, User $actor, string $prefix): array
    {
        app(CurrentPropertyService::class)->setPropertyId($property->id);
        setPermissionsTeamId($property->id);
        $department = $this->createDepartment($property);
        $category = VendorCategory::create(['property_id' => $property->id, 'category_code' => $prefix, 'name' => 'Synthetic category '.$prefix]);
        $vendor = Vendor::create(['company_id' => $property->company_id, 'vendor_category_id' => $category->id, 'vendor_code' => $prefix, 'name' => 'Synthetic vendor '.$prefix, 'is_active' => true, 'is_approved' => true]);
        $location = InventoryLocation::create(['property_id' => $property->id, 'name' => 'Store '.$prefix, 'type' => 'store']);
        $itemCategory = InventoryCategory::create(['property_id' => $property->id, 'name' => 'Receiving '.$prefix]);
        $item = InventoryItem::create(['property_id' => $property->id, 'category_id' => $itemCategory->id, 'sku' => 'ITEM-'.$prefix, 'name' => 'Item '.$prefix, 'inventory_type' => 'goods', 'is_active' => true]);
        $unit = InventoryUnit::create(['property_id' => $property->id, 'name' => 'Each', 'code' => 'EA']);
        $orders = [];
        foreach ([
            'controlled' => [PurchaseOrderStatusEnum::PartiallyReceived, 'inventory_goods_receipt'],
            'legacy' => [PurchaseOrderStatusEnum::Approved, 'legacy_receiving_document'],
            'pending' => [PurchaseOrderStatusEnum::PendingReview, 'inventory_goods_receipt'],
        ] as $kind => [$status, $source]) {
            $pr = PurchaseRequest::create([
                'property_id' => $property->id, 'department_id' => $department->id,
                'requester_id' => $actor->id, 'request_no' => 'PR-'.$prefix.'-'.$kind,
                'required_date' => now()->addWeek(), 'status' => PurchaseRequestStatusEnum::Approved,
            ]);
            $po = PurchaseOrder::create([
                'property_id' => $property->id, 'vendor_id' => $vendor->id, 'purchase_request_id' => $pr->id,
                'po_no' => 'PO-'.$prefix.'-'.$kind, 'issue_date' => now(), 'expected_delivery_date' => now()->addWeek(),
                'created_by' => $actor->id, 'status' => $status,
            ]);
            DB::table('purchase_order_receipt_source_authorities')->insert([
                'id' => (string) Str::ulid(), 'property_id' => $property->id, 'purchase_order_id' => $po->id,
                'source_type' => $source, 'binding_reason' => 'isolated_handoff_projection_test',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($kind === 'controlled') {
                foreach ([[10, 2], [5, 5], [7, 0]] as [$ordered, $received]) {
                    DB::table('purchase_order_lines')->insert([
                        'id' => (string) Str::ulid(), 'purchase_order_id' => $po->id,
                        'inventory_item_id' => $item->id, 'description' => 'Synthetic receiving line',
                        'unit_id' => $unit->id, 'ordered_quantity' => $ordered, 'received_quantity' => $received,
                        'unit_cost' => 10, 'line_total' => $ordered * 10, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $orders[$kind] = $po;
        }
        return $orders;
    }

    private function fixture(array $additionalPermissions = []): array
    {
        $company = $this->createCompany();
        $property = $this->createProperty($company);
        $actor = $this->createActor($property, 'f28-local@example.test');
        app(CurrentPropertyService::class)->setPropertyId($property->id);
        setPermissionsTeamId($property->id);
        foreach (['purchasing.purchase-order.view', ...$additionalPermissions] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $local = $this->orders($property, $actor, 'LOCAL');
        // Distinct property within the same company must also remain inaccessible.
        $foreign = $this->createProperty($company);
        $foreignOrders = $this->orders($foreign, $this->createActor($foreign, 'f28-foreign@example.test'), 'FOREIGN');
        $this->clearContext();
        return [$company, $actor, $local, $foreignOrders];
    }

    private function clearContext(): void
    {
        auth()->forgetGuards();
        app(CurrentPropertyService::class)->clear();
    }

    private function login(Company $company, User $actor): void
    {
        $login = $this->withSession(['login.tenant_id' => $company->id])->post('/login', [
            'email' => $actor->email, 'password' => 'password',
        ]);
        $login->assertRedirect('/frontdesk');
        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue())->withCredentials();
        $this->clearContext();
    }

    private function procurementProjection(): array
    {
        $this->clearContext();
        $response = $this->get('/operations/procurement')->assertOk()->assertInertia();
        return [$response->inertiaProps('abilities'), collect($response->inertiaProps('purchaseOrders'))->keyBy('id')];
    }

    private function destination(array $query = [])
    {
        $this->clearContext();
        return $this->get('/operations/inventory/goods-receipts'.($query ? '?'.http_build_query($query) : ''));
    }

    public function test_order_reader_without_receiving_permission_keeps_source_projection_but_no_link(): void
    {
        [$company, $actor, $local, $foreign] = $this->fixture();
        $this->login($company, $actor);
        [$abilities, $rows] = $this->procurementProjection();
        $this->assertFalse($abilities['receiving_workspace_view']);
        $this->assertCount(3, $rows);
        $this->assertTrue($rows[$local['controlled']->id]['receiving_eligible']);
        $this->assertNull($rows[$local['controlled']->id]['receiving_url']);
        foreach (['legacy', 'pending'] as $kind) {
            $this->assertFalse($rows[$local[$kind]->id]['receiving_eligible']);
            $this->assertNull($rows[$local[$kind]->id]['receiving_url']);
        }
        $this->assertFalse($rows->has($foreign['controlled']->id));
        $this->destination(['purchase_order_id' => $local['controlled']->id])->assertForbidden();
        $this->assertDatabaseCount('goods_receipts', 0);
    }

    public function test_ledger_reader_handoff_highlights_only_existing_scoped_controlled_order_and_cannot_create(): void
    {
        [$company, $actor, $local, $foreign] = $this->fixture(['inventory.ledger.view']);
        $this->login($company, $actor);
        [$abilities, $rows] = $this->procurementProjection();
        $this->assertTrue($abilities['receiving_workspace_view']);
        $id = $local['controlled']->id;
        $this->assertStringContainsString('purchase_order_id='.$id, $rows[$id]['receiving_url']);
        $this->assertNull($rows[$local['legacy']->id]['receiving_url']);
        $this->assertNull($rows[$local['pending']->id]['receiving_url']);
        $response = $this->destination(['purchase_order_id' => $id])->assertOk()->assertInertia();
        $this->assertTrue($response->inertiaProps('handoffRequested'));
        $this->assertSame($id, $response->inertiaProps('focusedPurchaseOrderId'));
        $this->assertFalse($response->inertiaProps('canReceive'));
        $this->assertSame([], $response->inertiaProps('receivingLocations'));
        $this->assertFalse($response->inertiaProps('confirmationExists'));
        $this->assertSame([$id], array_column($response->inertiaProps('approvedPos'), 'id'));
        foreach ([$local['legacy']->id, $local['pending']->id, $foreign['controlled']->id, (string) Str::ulid(), ['invalid']] as $requested) {
            $response = $this->destination(['purchase_order_id' => $requested])->assertOk()->assertInertia();
            $this->assertTrue($response->inertiaProps('handoffRequested'));
            $this->assertNull($response->inertiaProps('focusedPurchaseOrderId'));
            $this->assertSame([$id], array_column($response->inertiaProps('approvedPos'), 'id'));
            $this->assertStringNotContainsString($foreign['controlled']->po_no, $response->getContent());
        }
        // Existing mutation guard must remain authoritative even for a real
        // authenticated ledger reader with the correct local PO.
        Permission::findOrCreate('inventory.purchasing.goods-receipt.receive', 'web');
        $this->clearContext();
        $this->postJson('/operations/inventory/goods-receipts', ['purchase_order_id' => $id])->assertForbidden();
        $this->assertDatabaseCount('goods_receipts', 0);
    }

    public function test_receiver_can_enter_and_selection_is_read_only_until_explicit_action(): void
    {
        [$company, $actor, $local] = $this->fixture(['inventory.purchasing.goods-receipt.receive']);
        $this->login($company, $actor);
        [$abilities, $rows] = $this->procurementProjection();
        $this->assertTrue($abilities['receiving_workspace_view']);
        $id = $local['controlled']->id;
        $this->assertNotNull($rows[$id]['receiving_url']);
        $response = $this->destination()->assertOk()->assertInertia();
        $this->assertFalse($response->inertiaProps('handoffRequested'));
        $this->assertNull($response->inertiaProps('focusedPurchaseOrderId'));
        $this->assertTrue($response->inertiaProps('canReceive'));
        $response = $this->destination(['purchase_order_id' => $id])->assertOk()->assertInertia();
        $this->assertSame($id, $response->inertiaProps('focusedPurchaseOrderId'));
        $this->assertTrue($response->inertiaProps('canReceive'));
        $this->assertFalse($response->inertiaProps('confirmationExists'));
        $this->assertDatabaseCount('goods_receipts', 0);
    }
    public function test_receiver_has_scoped_locations_and_remaining_quantity_and_creates_only_selected_draft_line(): void
    {
        [$company, $actor, $local, $foreign] = $this->fixture(['inventory.purchasing.goods-receipt.receive']);
        $po = $local['controlled'];
        $locationId = DB::table('inventory_locations')->where('property_id', $po->property_id)->value('id');
        $foreignLocation = DB::table('inventory_locations')->where('property_id', $foreign['controlled']->property_id)->value('id');
        $deleted = InventoryLocation::create(['property_id' => $po->property_id, 'name' => 'Deleted store', 'type' => 'store']);
        $deleted->delete();
        $this->login($company, $actor);
        $response = $this->destination()->assertOk()->assertInertia();
        $locations = $response->inertiaProps('receivingLocations');
        $this->assertSame([$locationId], array_column($locations, 'id'));
        $this->assertSame('Store LOCAL', $locations[0]['name']);
        $lines = collect($response->inertiaProps('approvedPos')[0]['lines']);
        $this->assertEqualsCanonicalizing([8, 0, 7], $lines->pluck('remaining_quantity')->all());
        $line = $lines->first(fn ($line) => $line['remaining_quantity'] == 8);
        $this->assertSame('Each', $line['unit']['name']);
        $data = ['purchase_order_id' => $po->id, 'lines' => [[
            'purchase_order_line_id' => $line['id'], 'inventory_location_id' => $locationId,
            'inventory_unit_id' => $line['unit_id'], 'received_quantity' => 3,
        ]]];
        foreach ([$foreignLocation, $deleted->id] as $bad) {
            $invalid = $data;
            $invalid['lines'][0]['inventory_location_id'] = $bad;
            $this->clearContext();
            $this->postJson('/operations/inventory/goods-receipts', $invalid)->assertUnprocessable()
                ->assertJsonValidationErrors('lines.0.inventory_location_id');
            $this->assertDatabaseCount('goods_receipts', 0);
        }
        $this->clearContext();
        $this->post('/operations/inventory/goods-receipts', $data)->assertRedirect();
        $this->assertDatabaseCount('goods_receipts', 1);
        $this->assertDatabaseHas('goods_receipts', ['purchase_order_id' => $po->id, 'property_id' => $po->property_id, 'status' => 'DRAFT']);
        $this->assertDatabaseCount('goods_receipt_lines', 1);
        $this->assertDatabaseHas('goods_receipt_lines', [
            'purchase_order_line_id' => $line['id'], 'inventory_location_id' => $locationId,
            'inventory_unit_id' => $line['unit_id'], 'received_quantity' => 3, 'stock_movement_id' => null,
        ]);
        $this->assertDatabaseHas('purchase_order_lines', ['id' => $line['id'], 'received_quantity' => 2]);
    }


    private function receiptForOrder(PurchaseOrder $order, string $status = 'DRAFT'): string
    {
        app(CurrentPropertyService::class)->setPropertyId($order->property_id);
        setPermissionsTeamId($order->property_id);
        $line = DB::table('purchase_order_lines')->where('purchase_order_id', $order->id)->where('ordered_quantity', 10)->first();
        $receipt = app(\Modules\Operations\Inventory\Services\ControlledGoodsReceiptPostingService::class)->createDraft(
            $order->id,
            [[
                'purchase_order_line_id' => $line->id,
                'inventory_location_id' => DB::table('inventory_locations')->where('property_id', $order->property_id)->value('id'),
                'inventory_unit_id' => $line->unit_id,
                'received_quantity' => 3,
            ]],
            $order->created_by,
        );
        if ($status !== 'DRAFT') {
            DB::table('goods_receipts')->where('id', $receipt->id)->update(['status' => $status]);
        }
        $this->clearContext();
        return $receipt->id;
    }

    private function detail(string $id)
    {
        $this->clearContext();
        return $this->get('/operations/inventory/goods-receipts/'.$id);
    }

    public function test_receipt_detail_order_only_cannot_read_direct_local_receipt(): void
    {
        [$company, $actor, $local, $foreign] = $this->fixture();
        foreach (['inventory.purchasing.goods-receipt.receive', 'inventory.purchasing.goods-receipt.exception.resolve'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $id = $this->receiptForOrder($local['controlled']);
        $foreignId = $this->receiptForOrder($foreign['controlled']);
        $this->login($company, $actor);
        $this->detail($id)->assertForbidden();
        $this->detail($foreignId)->assertNotFound();
        $this->assertDatabaseHas('goods_receipts', ['id' => $id, 'status' => 'DRAFT']);
    }

    public function test_receipt_detail_ledger_view_can_read_without_mutation_capabilities(): void
    {
        [$company, $actor, $local, $foreign] = $this->fixture(['inventory.ledger.view']);
        $id = $this->receiptForOrder($local['controlled'], 'CONFIRMATION_PENDING');
        $foreignId = $this->receiptForOrder($foreign['controlled']);
        $this->login($company, $actor);
        $response = $this->detail($id)->assertOk()->assertInertia();
        $this->assertSame(['canViewWorkspace' => true, 'canReceive' => false, 'canReport' => false, 'canResolve' => false], $response->inertiaProps('capabilities'));
        $this->assertEquals(8, $response->inertiaProps('receipt')['lines'][0]['purchase_order_line']['remaining_quantity']);
        $this->detail($foreignId)->assertNotFound();
        foreach (['confirm', 'post', 'exceptions', 'void'] as $action) {
            $this->clearContext();
            $this->postJson('/operations/inventory/goods-receipts/'.$id.'/'.$action, [])->assertForbidden();
        }
        $this->assertDatabaseHas('goods_receipts', ['id' => $id, 'status' => 'CONFIRMATION_PENDING']);
    }

    public function test_receipt_detail_receiver_retains_controls_and_no_resolver_grant(): void
    {
        [$company, $actor, $local] = $this->fixture(['inventory.purchasing.goods-receipt.receive']);
        $id = $this->receiptForOrder($local['controlled']);
        $this->login($company, $actor);
        $response = $this->detail($id)->assertOk()->assertInertia();
        $this->assertSame(['canViewWorkspace' => true, 'canReceive' => true, 'canReport' => true, 'canResolve' => false], $response->inertiaProps('capabilities'));
        $this->assertEquals(8, $response->inertiaProps('receipt')['lines'][0]['purchase_order_line']['remaining_quantity']);
    }

    public function test_receipt_detail_resolver_only_retains_existing_direct_workflow_without_workspace_or_receiving_grant(): void
    {
        [$company, $actor, $local, $foreign] = $this->fixture(['inventory.purchasing.goods-receipt.exception.resolve']);
        $id = $this->receiptForOrder($local['controlled']);
        $foreignId = $this->receiptForOrder($foreign['controlled']);
        $this->login($company, $actor);
        $this->destination()->assertForbidden();
        $response = $this->detail($id)->assertOk()->assertInertia();
        $this->assertSame(['canViewWorkspace' => false, 'canReceive' => false, 'canReport' => false, 'canResolve' => true], $response->inertiaProps('capabilities'));
        $this->detail($foreignId)->assertNotFound();
        $this->assertDatabaseHas('goods_receipts', ['id' => $id, 'status' => 'DRAFT']);
    }
}
