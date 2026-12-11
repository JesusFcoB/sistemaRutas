<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Jobs\ProcessReportJob;
use Tests\TestCase;

class ReportStoreTest extends TestCase
{
    public function test_report_store_requires_location(): void
    {
        $response = $this->postJson('/api/reports', ['category' => 'pothole']);
        $response->assertStatus(422);
    }

    public function test_report_store_rejects_missing_mode(): void
    {
        $response = $this->postJson('/api/reports', [
            'lat' => 20.67,
            'lon' => -103.34,
        ]);
        $response->assertStatus(422);
        $response->assertJsonPath('ok', false);
    }

    public function test_text_report_can_be_queued_async(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/reports', [
            'lat' => 20.67,
            'lon' => -103.34,
            'text' => 'Hay un bache enorme en la avenida principal',
            'async' => true,
        ]);

        $response->assertStatus(202);
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('queued', true);
        Queue::assertPushed(ProcessReportJob::class);
    }
}
