<?php

namespace Tests\Feature;

use App\Models\Lift;
use App\Models\User;
use App\Services\Lifts\LiftService;
use App\Services\Parsers\EgegeshParser;
use App\Telegram\Callbacks\LiftVoteCallback;
use App\Telegram\Commands\LiftsCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery;
use Telegram\Bot\Laravel\Facades\Telegram;
use Telegram\Bot\Objects\CallbackQuery;
use Tests\TestCase;

class LiftVoteTest extends TestCase
{
    use RefreshDatabase;

    private LiftService $service;

    private Lift $lift;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.lifts.vote_threshold' => 2, 'services.lifts.vote_minutes' => 120]);
        $this->service = new LiftService();
        $this->lift = Lift::query()->create(['name' => 'Асыр', 'is_active' => true, 'data' => ['operator' => 'Сектор Е']]);
    }

    private function vote(bool $isActive, ?User $user = null): ?array
    {
        return $this->service->vote($this->lift, ($user ?? User::factory()->create())->id, $isActive);
    }

    private function sitePage(string $status): string
    {
        return '<div class="accord__title"><div class="accord__status"><img title="' . $status . '"></div>'
            . '<div class="accord__operator">Сектор Е</div><div class="accord__name-text">Асыр</div>'
            . '<div class="accord__rise_time">7 мин</div><div class="accord__length">1500 м</div>'
            . '<div class="accord__icon"><img src="/i.svg"></div></div>';
    }

    public function test_switches_after_threshold_and_keeps_votes_as_confirmations(): void
    {
        $user = User::factory()->create();

        $this->assertSame([0, 1], $this->vote(false, $user));
        // the same user voting again is still one vote
        $this->assertSame([0, 1], $this->vote(false, $user));
        $this->assertTrue($this->lift->fresh()->is_active);

        $this->assertSame([0, 2], $this->vote(false));
        $this->assertFalse($this->lift->is_active);
        $this->assertTrue($this->lift->votedRecently());

        // one vote back is not enough: counting against the new status starts from zero
        $this->travel(1)->minutes();
        $this->assertSame([1, 2], $this->vote(true));
        $this->assertFalse($this->lift->fresh()->is_active);
    }

    public function test_old_votes_do_not_count(): void
    {
        $this->vote(false);
        $this->travel(121)->minutes();
        $this->vote(false);

        $this->assertTrue($this->lift->fresh()->is_active);
    }

    public function test_admin_pinned_status_ignores_votes(): void
    {
        $this->lift->update(['enabled_at' => now(), 'enabled_by' => User::factory()->create()->id]);

        $this->assertNull($this->vote(false));
        $this->assertDatabaseCount('lift_votes', 0);
    }

    public function test_site_wins_again_once_votes_get_old(): void
    {
        $this->vote(false);
        $this->vote(false);

        (new EgegeshParser())->parse($this->sitePage('Работает'));
        $this->assertFalse($this->lift->fresh()->is_active);

        $this->travel(121)->minutes();
        (new EgegeshParser())->parse($this->sitePage('Работает'));
        $this->assertTrue($this->lift->fresh()->is_active);
    }

    public function test_push_with_info_only_updates_lifts(): void
    {
        config(['services.egegesh.push_token' => 't0ken']);

        $this->post('/egegesh/push', ['info' => UploadedFile::fake()->createWithContent('info.html', $this->sitePage('Не работает'))], ['Authorization' => 'Bearer t0ken'])
            ->assertOk();

        $this->assertFalse($this->lift->fresh()->is_active);
    }

    public function test_telegram_vote_button(): void
    {
        $user = User::factory()->create(['telegram_id' => 555]);
        $telegram = Mockery::mock();
        Telegram::swap($telegram);
        $telegram->shouldReceive('answerCallbackQuery')->once()->withArgs(fn (array $p) => str_contains($p['text'], 'Голос учтен'));
        $telegram->shouldReceive('editMessageText')->once()->withArgs(fn (array $p) => str_contains($p['text'], '🔴 1'));

        (new LiftVoteCallback())->handle(new CallbackQuery([
            'id' => 'cb1',
            'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'T'],
            'data' => "vote:{$this->lift->id}:0",
            'message' => ['message_id' => 10, 'chat' => ['id' => 555, 'type' => 'private'], 'date' => 1],
        ]));

        $this->assertDatabaseHas('lift_votes', ['lift_id' => $this->lift->id, 'user_id' => $user->id, 'is_active' => false]);
    }

    public function test_status_message_shows_votes(): void
    {
        $this->assertStringNotContainsString('🗳', LiftsCommand::statusText());

        $this->vote(false);
        $this->assertStringContainsString('🟢 Асыр · 🗳 0✅ 1❌', LiftsCommand::statusText());

        $this->vote(false);
        $this->assertStringContainsString('🔴 Асыр 👥 · 🗳 0✅ 2❌', LiftsCommand::statusText());
    }
}
