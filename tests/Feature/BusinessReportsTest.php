<?php

namespace Tests\Feature;

use App\Http\Requests\Tenant\Daybook\DaybookIndexRequest;
use App\Services\Tenant\Daybook\DaybookService;
use App\Services\Tenant\Ledger\LedgerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class BusinessReportsTest extends TestCase
{
    public function test_report_dates_and_limits_are_validated(): void
    {
        $rules = (new DaybookIndexRequest)->rules();
        foreach ([[], ['date' => 'bad'], ['date' => '2026-12-16', 'limit' => 101], ['date' => '2026-12-16', 'shift' => 'morning']] as $invalid) {
            $this->assertTrue(Validator::make($invalid, $rules)->fails());
        }
        $this->assertTrue(Validator::make(['date' => '2026-12-16', 'shift' => 'all'], $rules)->passes());
    }

    public function test_date_scoped_daybook_totals_keep_real_zero_and_ignore_deleted_rows(): void
    {
        $date = '2026-12-16';
        foreach (['payments (date text, payment_method text, amount real, deleted_at text)',
            'balances (date text, opening_balance real, closing_balance real, deleted_at text)',
            'credits (date text, amount real)', 'cheques (date text, amount real, deleted_at text)',
            'invoice_returns (return_date text, total real, deleted_at text)',
            'daybooks (id integer primary key, date text, name text, amount real)'] as $schema) {
            DB::statement('create table '.$schema);
        }
        DB::table('daybooks')->insert([['date' => $date, 'name' => 'Receipt', 'amount' => 25], ['date' => '2026-12-15', 'name' => 'Other', 'amount' => 80]]);
        DB::table('payments')->insert(['date' => $date, 'payment_method' => 'cash', 'amount' => 25]);
        DB::table('payments')->insert(['date' => $date, 'payment_method' => 'fonepay', 'amount' => 60, 'deleted_at' => $date]);
        DB::table('balances')->insert(['date' => $date, 'opening_balance' => 55, 'closing_balance' => 0]);
        DB::table('invoice_returns')->insert(['return_date' => $date, 'total' => 5]);
        $service = app(DaybookService::class);
        $request = Request::create('/api/daybook', 'GET', ['date' => $date]);
        $data = $service->paginate($request)->getData(true);
        $this->assertEquals(25, $data['summary']['grossSales']);
        $this->assertEquals(0, $data['summary']['closingBalance']);
        $this->assertSame(1, $data['pagination']['total']);
        $this->assertSame('Receipt', $data['data'][0]['name']);
        DB::table('balances')->update(['closing_balance' => null]);
        $this->assertEquals(75, $service->paginate($request)->getData(true)['summary']['closingBalance']);
    }

    public function test_ledger_without_a_party_filter_only_returns_the_requested_fiscal_year(): void
    {
        DB::statement('create table ledgers (id integer primary key,date text,miti text,party_id integer,party_type text,reference_id integer,reference_type text,debit real,credit real,deleted_at text)');
        foreach (['2083-03-30', '2083-04-01', '2084-03-31', '2084-04-01'] as $miti) {
            DB::table('ledgers')->insert(['miti' => $miti, 'debit' => 12]);
        }
        $data = app(LedgerService::class)->paginate(Request::create('/api/ledger', 'GET', ['fiscal_year' => '2083/84']));
        $this->assertSame(2, $data['meta']['total']);
        $this->assertSame(['2084-03-31', '2083-04-01'], array_column($data['data']->resolve(), 'miti'));
    }

    public function test_ledger_date_filters_use_inclusive_indexable_comparisons(): void
    {
        DB::statement('create table ledgers (id integer primary key,date text,miti text,party_id integer,party_type text,reference_id integer,reference_type text,debit real,credit real,deleted_at text)');
        foreach (['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'] as $date) {
            DB::table('ledgers')->insert(['date' => $date, 'miti' => '2083-09-01']);
        }
        DB::enableQueryLog();
        foreach ([
            [['date' => '2026-12-16'], [3]],
            [['date_from' => '2026-12-15', 'date_upto' => '2026-12-16'], [3, 2]],
        ] as [$filters,$ids]) {
            $request = Request::create('/api/ledger', 'GET', $filters + ['fiscal_year' => '2083/84']);
            $report = app(LedgerService::class)->paginate($request);
            $this->assertSame($ids, array_column($report['data']->resolve(), 'id'));
        }
        foreach (DB::getQueryLog() as $query) {
            $this->assertStringNotContainsString('strftime(', strtolower($query['query']));
        }
    }
}
