<?php

namespace Tests\Feature;

use App\Http\Requests\Tenant\Cheque\ChequeRequest;
use App\Http\Requests\Tenant\Invoice\InvoiceRequest;
use App\Http\Requests\Tenant\Payment\PaymentRequest;
use App\Models\Tenant\Customer\Customer;
use App\Models\Tenant\Supplier\Supplier;
use App\Services\Tenant\Cheque\ChequeService;
use App\Services\Tenant\Invoice\InvoiceService;
use App\Services\Tenant\Payment\PaymentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentPostingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'customers (id integer primary key, name text, credit_balance real, deleted_at text)',
            'suppliers (id integer primary key, name text, opening_balance real, deleted_at text)',
            'payments (id integer primary key, party_type text,party_id integer,date text,miti text,amount real,payment_method text,is_posted integer,created_at text,updated_at text,deleted_at text)',
            'ledgers (id integer primary key,party_type text,party_id integer,reference_type text,reference_id integer,date text,miti text,debit real,credit real,balance real,remarks text,created_at text,updated_at text,deleted_at text)',
            'audit_logs (id integer primary key,auditable_type text,auditable_id integer,action text,old_values text,new_values text,admin_user_id integer,ip_address text,user_agent text,description text,created_at text,updated_at text)',
        ] as $schema) {
            DB::statement('create table '.$schema);
        }
        DB::table('customers')->insert(['name' => 'Buyer', 'credit_balance' => 100]);
        DB::table('suppliers')->insert(['name' => 'Vendor', 'opening_balance' => 200]);
    }

    private function input(string $date, float $amount, string $type = 'customer'): array
    {
        return ['date' => $date, 'amount' => $amount, 'type' => $type, 'party_id' => 1, 'payment_method' => 'cash'];
    }

    public function test_posting_failure_rolls_back_payment_and_audit(): void
    {
        DB::statement("CREATE TRIGGER fail_post BEFORE INSERT ON ledgers BEGIN SELECT RAISE(ABORT, 'ledger unavailable'); END");
        try {
            app(PaymentService::class)->store($this->input('2026-01-01', 10));
            $this->fail('Expected ledger failure');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('ledger unavailable', $exception->getMessage());
        }
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_append_backdate_move_and_delete_rebuild_running_balances(): void
    {
        $service = app(PaymentService::class);
        $customer = Customer::findOrFail(1);
        $service->store($this->input('2026-01-02', 10.25));
        $service->store($this->input('2026-01-02', 5.50));
        $this->assertEquals(84.25, $customer->closing_balance);
        $early = $service->store($this->input('2026-01-01', 10));
        $this->assertEquals(74.25, $customer->closing_balance);
        $service->update($early->id, $this->input('2026-01-01', 25, 'supplier'));
        $this->assertEquals(84.25, $customer->closing_balance);
        $supplier = Supplier::findOrFail(1);
        $this->assertEquals(175, $supplier->closing_balance);
        $service->store($this->input('2026-01-02', 15, 'supplier'));
        $this->assertEquals(160, $supplier->closing_balance);
        $service->delete($early->id);
        $this->assertEquals(185, $supplier->closing_balance);
        $this->assertSame(3, DB::table('ledgers')->whereNull('deleted_at')->count());
    }

    public function test_invalid_payment_inputs_fail_before_posting(): void
    {
        $rules = (new PaymentRequest)->rules();
        $valid = $this->input('2026-01-02', 12.50);
        $this->assertTrue(validator($valid, $rules)->passes());
        foreach ([['type' => 'unknown'], ['date' => null], ['amount' => null], ['amount' => -5], ['amount' => 0], ['amount' => '1.005']] as $invalid) {
            $this->assertTrue(validator($invalid + $valid, $rules)->fails());
        }
    }

    public function test_failed_edit_keeps_original_payment_and_balance(): void
    {
        $service = app(PaymentService::class);
        $payment = $service->store($this->input('2026-01-01', 10));
        DB::statement("CREATE TRIGGER fail_edit BEFORE UPDATE ON ledgers BEGIN SELECT RAISE(ABORT, 'ledger unavailable'); END");
        try {
            $service->update($payment->id, $this->input('2026-01-01', 20));
            $this->fail('Expected ledger failure');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('ledger unavailable', $exception->getMessage());
        }
        $this->assertEquals(10, $payment->fresh()->amount);
        $this->assertEquals(90, Customer::findOrFail(1)->closing_balance);
    }

    private function prepareCheques(): void
    {
        DB::statement('create table cheques (id integer primary key,party_type text,party_id integer,type text,cheque_number text,date text,miti text,amount real,status text,is_posted integer,created_at text,updated_at text,deleted_at text)');
    }

    public function test_cheques_and_payments_share_balances_and_cancel_atomically(): void
    {
        $this->prepareCheques();
        $customer = Customer::findOrFail(1);
        $service = app(ChequeService::class);
        $input = $this->input('2026-01-02', 10) + ['cheque_number' => 'test', 'status' => 'pending', 'miti' => '2082-09-18'];
        $cheque = $service->store($input);
        $this->assertEquals(1, $cheque->fresh()->is_posted);
        app(PaymentService::class)->store($this->input('2026-01-02', 5));
        $this->assertEquals(85, $customer->closing_balance);
        $service->chequeClear($cheque->id, ['status' => 'cleared']);
        $this->assertEquals(85, $customer->closing_balance);
        $service->chequeCancel($cheque->id, ['status' => 'cancelled']);
        $this->assertEquals(95, $customer->closing_balance);
        $this->assertEquals(0, $cheque->fresh()->is_posted);
        $this->assertSame(1, DB::table('ledgers')->whereNull('deleted_at')->count());
    }

    public function test_failed_cheque_post_leaves_no_partial_records(): void
    {
        $this->prepareCheques();
        DB::statement("CREATE TRIGGER fail_cheque BEFORE INSERT ON ledgers BEGIN SELECT RAISE(ABORT,'unavailable'); END");
        try {
            app(ChequeService::class)->store($this->input('2026-01-02', 10) + ['status' => 'pending']);
            $this->fail('Expected a failed posting');
        } catch (QueryException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
        $this->assertDatabaseCount('cheques', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_invoice_stock_exhaustion_rolls_back_items_and_movements(): void
    {
        foreach ([
            'product_types (id integer primary key,name text)',
            'products (id integer primary key,product_name text,product_type_id integer,quantity real,updated_at text,deleted_at text)',
            'product_type_stocks (id integer primary key,product_id integer,product_type_id integer,quantity real,created_at text,updated_at text)',
            'stock_movements (id integer primary key,product_id integer,product_type_id integer,direction text,quantity real,reference_type text,reference_id integer,reference_line_id integer,date text,remarks text,created_at text,updated_at text)',
            'invoices (id integer primary key,invoice_date text,invoice_miti text,total real,created_at text,updated_at text,deleted_at text)',
            'invoice_items (id integer primary key,invoice_id integer,product_id integer,description text,quantity integer,rate real,amount real,deleted_at text)',
        ] as $schema) {
            DB::statement('create table '.$schema);
        }
        DB::table('products')->insert(['product_name' => 'Test', 'product_type_id' => 1, 'quantity' => 1]);
        DB::table('stock_movements')->insert(['product_id' => 1, 'product_type_id' => 1, 'direction' => 'in', 'quantity' => 1, 'reference_type' => 'opening']);
        $service = app(InvoiceService::class);
        $payload = ['invoice_date' => '2026-01-02', 'invoice_miti' => '2082-09-18', 'total' => 10, 'items' => [['product_id' => 1, 'quantity' => 1, 'rate' => 10, 'amount' => 10]]];
        $invoice = $service->store($payload);
        $this->assertNotFalse($invoice);
        try {
            $service->store($payload);
            $this->fail('Sold the same unit twice');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Insufficient stock', $e->getMessage());
        }
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 1);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertEquals(0, DB::table('products')->value('quantity'));
        $service->delete($invoice->id);
        $this->assertEquals(1, DB::table('products')->value('quantity'));
        $this->assertEquals(1, DB::table('product_type_stocks')->value('quantity'));
    }

    public function test_document_validation_rejects_invalid_stock_and_cheque_amounts(): void
    {
        $invoice = InvoiceRequest::create('/api/invoice', 'POST');
        $data = ['invoice_date' => '2026-12-17', 'invoice_miti' => '2083-09-02', 'payment_type' => 'cash', 'shift' => 'morning', 'tax' => 0, 'sub_total' => 10, 'total' => 10, 'items' => [['quantity' => 1, 'amount' => 10, 'rate' => 10, 'description' => 'Item']]];
        $this->assertTrue(validator($data, $invoice->rules())->passes());
        foreach ([0, -1, 1.5] as $quantity) {
            $data['items'][0]['quantity'] = $quantity;
            $this->assertTrue(validator($data, $invoice->rules())->errors()->has('items.0.quantity'));
        }
        $rules = (new ChequeRequest)->rules();
        $cheque = $this->input('2026-12-17', 5) + ['miti' => '2083-09-02', 'status' => 'pending', 'cheque_number' => 'sample'];
        $this->assertTrue(validator($cheque, $rules)->passes());
        foreach ([0, -1, '0.001'] as $amount) {
            $this->assertTrue(validator(['amount' => $amount] + $cheque, $rules)->errors()->has('amount'));
        }
    }
}
