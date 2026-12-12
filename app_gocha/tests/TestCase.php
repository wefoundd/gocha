<?php

namespace Tests;

use App\Services\Auth\AccountDeletionService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUpTraits()
    {
        // RefreshDatabase (on a database file or server, not SQLite in
        // memory) and DatabaseTransactions wrap each test in a transaction.
        // Account deletion refuses to run inside a caller's transaction (it
        // could not retry a deadlock); the test's own is not a caller's, so
        // the guard must not count it.
        $uses = parent::setUpTraits();
        AccountDeletionService::$ambientTransactionLevel = DB::transactionLevel();

        return $uses;
    }
}
