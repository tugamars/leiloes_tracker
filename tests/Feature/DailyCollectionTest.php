<?php

namespace Tests\Feature;

use Tests\TestCase;

final class DailyCollectionTest extends TestCase
{
    public function test_daily_collection_requires_enabled_collection(): void
    {
        config(['collector.enabled' => false]);

        $this->artisan('collector:daily')->assertFailed();
    }

    public function test_daily_collection_requires_persistent_storage_and_hmac(): void
    {
        config(['collector.enabled' => true, 'collector.process_hmac_key' => null, 'leiloes.storage_disk' => 's3']);
        $this->artisan('collector:daily')->assertFailed();

        config(['collector.process_hmac_key' => 'test-key', 'leiloes.storage_disk' => 'local']);
        $this->artisan('collector:daily')->assertFailed();
    }
}
