<?php

declare(strict_types=1);

namespace App\Services\Lifts;

use App\Models\Lift;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class LiftService
{
	protected array $data;

	public function createOrUpdateLift(array $data)
	{
		$this->data = $data;

		$lift = Lift::query()
			->updateOrCreate([
				'name' => $this->getStringValue('name')
			], [
				'raise_time' => $this->getIntValue('rise_time'),
				'length' => $this->getIntValue('length'),
				'data' => [
					'operator' => $this->getStringValue('operator')
				]
			]);

		$lift->update([
			'is_active' => $this->getStatus($lift),
		]);

		if ($lift->wasRecentlyCreated || $lift->wasChanged('is_active')) {
			Log::channel('egegesh')->info('lifts: status changed', [
				'name' => $lift->name,
				'is_active' => $lift->is_active,
				'site_status' => $this->getStringValue('status'),
				'override' => $lift->status,
				'new' => $lift->wasRecentlyCreated,
			]);
		}
	}

	/**
	 * Records what a user sees on the spot and switches the lift once enough fresh votes disagree with it.
	 * Votes are kept after a switch, so the card shows how many people confirmed the current status.
	 *
	 * @return array{0: int, 1: int}|null votes [working, not working] since the last switch; null if an admin pinned the status
	 */
	public function vote(Lift $lift, int $userId, bool $isActive): ?array
	{
		if ($lift->status !== 'auto') {
			return null;
		}

		$now = now();
		DB::table('lift_votes')->upsert(
			[['lift_id' => $lift->id, 'user_id' => $userId, 'is_active' => $isActive, 'created_at' => $now, 'updated_at' => $now]],
			['lift_id', 'user_id'],
			['is_active', 'updated_at'],
		);

		$tally = $this->tally($lift);
		if ($tally[$lift->is_active ? 1 : 0] < config('services.lifts.vote_threshold')) {
			return $tally;
		}

		$lift->update(['is_active' => !$lift->is_active, 'voted_at' => $now]);
		Log::channel('egegesh')->info('lifts: status switched by votes', ['name' => $lift->name, 'is_active' => $lift->is_active, 'votes' => $tally]);

		return $this->tally($lift);
	}

	/**
	 * @return array{0: int, 1: int} fresh votes [working, not working], only those after the last switch by votes
	 */
	public function tally(Lift $lift): array
	{
		$since = now()->subMinutes(config('services.lifts.vote_minutes'));
		// the votes that made the switch count as confirmations, so ">=" and not ">"
		$since = $lift->voted_at?->max($since) ?? $since;

		$votes = DB::table('lift_votes')
			->where('lift_id', $lift->id)
			->where('updated_at', '>=', $since)
			->pluck('is_active');

		return [$votes->filter()->count(), $votes->reject()->count()];
	}

	protected function getStringValue(string $key): string
	{
		return trim((string) Arr::get($this->data, $key));
	}

	protected function getIntValue(string $key): int
	{
		return (int)filter_var(Arr::get($this->data, $key), FILTER_SANITIZE_NUMBER_INT);
	}

	protected function getStatus(Lift $lift): bool
	{
		$isEnabled = !is_null($lift->enabled_at) && !is_null($lift->enabled_by);
		$isDisabled = !is_null($lift->disabled_at) && !is_null($lift->disabled_by);

		if ($isEnabled && $isDisabled) {
			return $lift->enabled_at > $lift->disabled_at;
		}
		elseif ($isEnabled) {
			return true;
		}
		elseif ($isDisabled) {
			return false;
		}

		// users on the spot are fresher than the site for a while
		if ($lift->votedRecently()) {
			return $lift->is_active;
		}

		$status = $this->getStringValue('status');
		return match ($status) {
			'Работает' => true,
			default => false
		};
	}
}