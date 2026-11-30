<?php

namespace Tests\Feature;

use App\Models\Lift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Telegram\Bot\Laravel\Facades\Telegram;
use Telegram\Bot\Objects\Message;
use Tests\TestCase;

class ChannelPostTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        Lift::query()->create(['name' => 'Асыр', 'is_active' => true, 'data' => ['operator' => 'Сектор Е']]);
        $this->telegram = Mockery::mock();
        Telegram::swap($this->telegram);
    }

    public function test_edits_daily_post_only_when_text_changes(): void
    {
        // nothing posted yet -> nothing to edit
        $this->artisan('telegram:send-lifts-to-channel --edit')->assertSuccessful();

        $this->telegram->shouldReceive('sendMessage')->once()->andReturn(new Message(['message_id' => 42]));
        $this->artisan('telegram:send-lifts-to-channel')->assertSuccessful();

        // same text -> no Telegram call (the mock would fail on an unexpected one)
        $this->artisan('telegram:send-lifts-to-channel --edit')->assertSuccessful();

        Lift::query()->update(['is_active' => false]);
        $this->telegram->shouldReceive('editMessageText')->once()
            ->withArgs(fn (array $p) => $p['message_id'] === 42 && str_contains($p['text'], '🔴'));
        $this->artisan('telegram:send-lifts-to-channel --edit')->assertSuccessful();
        $this->artisan('telegram:send-lifts-to-channel --edit')->assertSuccessful();
    }

    public function test_deleted_post_stops_edits(): void
    {
        $this->telegram->shouldReceive('sendMessage')->once()->andReturn(new Message(['message_id' => 42]));
        $this->artisan('telegram:send-lifts-to-channel')->assertSuccessful();

        Lift::query()->update(['is_active' => false]);
        $this->telegram->shouldReceive('editMessageText')->once()->andThrow(new RuntimeException('Bad Request: message to edit not found'));
        $this->artisan('telegram:send-lifts-to-channel --edit')->assertSuccessful();

        Lift::query()->update(['is_active' => true]);
        $this->artisan('telegram:send-lifts-to-channel --edit')->assertSuccessful();
    }
}
