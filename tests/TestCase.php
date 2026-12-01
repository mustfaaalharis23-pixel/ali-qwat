<?php

namespace Tests;

use App\Invoices\TransferToChina;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * EN: Puts yuan in the yuan box, sent to China on the given date at 7 yuan for a dollar, so a test can pay a supplier.
     * AR: يحط يوان بصندوق اليوان، محوّل للصين بالتاريخ المحدد بسعر 7 يوان للدولار، حتى الاختبار يكدر يسدد مورد.
     */
    protected function fundYuanBox(float $yuan = 7_000_000, string $date = '2026-01-01'): void
    {
        (new TransferToChina)->handle(User::factory()->create(['is_super' => true]), round($yuan / 7, 2), $yuan, $date);
    }
}
