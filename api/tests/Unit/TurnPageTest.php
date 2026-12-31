<?php

use App\Support\Turn\TurnPage;

/**
 * TurnPage's words for the states START-3 added, from link_page()'s facts at a pinned time (no database): 18:40 Cairo,
 * the session's start at 18:00.
 */
function tpTurn(array $visits, int $mine, array $extra = []): array
{
    return array_merge(['near_at' => 3, 'mode' => 'queue', 'delay_minutes' => 0, 'session_start' => '2026-12-29T16:00:00Z',
        'history_median' => 12, 'history_count' => 20, 'synced_at' => '2026-12-29T16:39:00Z', 'visits' => $visits, 'mine' => $mine], $extra);
}

function tpVisit(string $status, int $position, ?string $arrived = null): array
{
    return ['status' => $status, 'position' => $position, 'scheduled_at' => null, 'arrived_at' => $arrived, 'started_at' => null, 'ended_at' => null];
}

test('nobody called 40 minutes after the start: the count, no start time, no "don\'t come yet"', function () {
    $view = TurnPage::view(tpTurn([tpVisit('booked', 1), tpVisit('booked', 2)], 1), null, '02 2123 4567', 'عيادة', '2026-12-29T16:40:00Z');

    expect($view)->toMatchArray(['state' => 'not_started', 'ahead' => 1, 'eta' => null, 'line' => 'نمرتك 2.', 'fresh_phone' => true])
        ->and($view['fresh'])->toStartWith('آخر حركة في الدور من 40 دقيقة.')
        ->and(array_column($view['buttons'], 0))->toBe(['on_way', 'postpone']);
});

test('facts with no near setting are near at 4 ahead', function () {
    $room = ['status' => 'in_room', 'position' => 1, 'scheduled_at' => null, 'arrived_at' => '2026-12-29T16:00:00Z',
        'started_at' => '2026-12-29T16:35:00Z', 'ended_at' => null];
    $turn = tpTurn([$room, tpVisit('booked', 2), tpVisit('booked', 3), tpVisit('booked', 4), tpVisit('booked', 5)], 4);
    unset($turn['near_at']);

    expect(TurnPage::view($turn, null, '02 2123 4567', 'عيادة', '2026-12-29T16:40:00Z'))->toMatchArray(['state' => 'near', 'ahead' => 4]);
});

test('the queue says when it last moved only with a phone to call', function () {
    $view = TurnPage::view(tpTurn([tpVisit('booked', 1), tpVisit('booked', 2)], 1), null, '', 'عيادة', '2026-12-29T16:40:00Z');

    expect($view['fresh'])->toBe('آخر حركة في الدور من 40 دقيقة.')->and($view['fresh_phone'])->toBeFalse();
});

test('every device off before the start with no known start: the page of the days before', function () {
    expect(TurnPage::view(tpTurn([tpVisit('booked', 1)], 0, ['session_start' => null, 'synced_at' => '2026-12-29T07:00:00Z']), null, null,
        'عيادة', '2026-12-29T14:00:00Z'))->toBeNull();
});
