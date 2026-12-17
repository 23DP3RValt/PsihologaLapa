<?php

use App\Models\Event;
use App\Models\Psychologist;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-12-16 09:00:00', 'Europe/Riga'));
    $this->psychologist = Psychologist::create([
        'name' => 'Psihologs', 'email' => 'psychologist@example.com',
        'password' => 'password', 'specialization' => 'Konsultācijas',
    ]);
    $this->client = User::factory()->create();
    $this->otherClient = User::factory()->create();
    $this->event = Event::create([
        'title' => 'Konsultācija', 'start' => '2026-12-20 09:00:00',
        'end' => '2026-12-20 10:00:00', 'psychologist_id' => $this->psychologist->id,
        'event_type' => 'konsultacija',
    ]);
});

it('requires at least 48 hours notice using Riga time', function ($seconds, $status) {
    $start = now('Europe/Riga')->addSeconds($seconds);
    $this->event->update([
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $start->copy()->addHour()->format('Y-m-d H:i:s'),
    ]);
    Sanctum::actingAs($this->client);
    $this->postJson("/api/events/{$this->event->id}/signup")->assertStatus($status);
    if ($status === 422) {
        expect($this->event->fresh()->client_id)->toBeNull();
        expect($this->event->fresh()->booking_status)->toBeNull();
    } else {
        expect($this->event->fresh()->booking_status)->toBe('pending');
    }
})->with([
    'more than 48 hours' => [48 * 3600 + 1, 200],
    'exactly 48 hours' => [48 * 3600, 200],
    'one second too late' => [48 * 3600 - 1, 422],
    'tomorrow' => [24 * 3600, 422],
    'past event' => [-3600, 422],
]);

it('holds a pending booking until its psychologist approves it', function () {
    Sanctum::actingAs($this->client);
    $this->postJson("/api/events/{$this->event->id}/signup", ['client_note' => 'Piezīme'])
        ->assertOk()->assertJsonPath('booking_status', 'pending');
    $this->getJson('/api/client/profile')->assertOk()->assertJsonCount(0, 'profile.signed_up_events');
    $this->getJson('/api/events')->assertOk()->assertJsonCount(0);

    Sanctum::actingAs($this->otherClient);
    $this->getJson('/api/events')->assertOk()->assertJsonCount(0);
    $this->postJson("/api/events/{$this->event->id}/signup")->assertStatus(409);

    Sanctum::actingAs($this->psychologist);
    $this->getJson('/api/events')->assertOk()->assertJsonPath('0.booking_status', 'pending')
        ->assertJsonPath('0.client_note', 'Piezīme');
    $this->postJson("/api/events/{$this->event->id}/review", ['decision' => 'approved'])
        ->assertOk()->assertJsonPath('booking_status', 'approved');
    $this->postJson("/api/events/{$this->event->id}/review", ['decision' => 'rejected'])->assertStatus(409);

    Sanctum::actingAs($this->client);
    $this->getJson('/api/client/profile')->assertOk()->assertJsonCount(1, 'profile.signed_up_events');
    $this->getJson('/api/events')->assertOk()->assertJsonCount(1);
    Sanctum::actingAs($this->otherClient);
    $this->getJson('/api/events')->assertOk()->assertJsonCount(0);
});

it('releases a rejected booking for another client', function () {
    Sanctum::actingAs($this->client);
    $this->postJson("/api/events/{$this->event->id}/signup", ['client_note' => 'Piezīme'])->assertOk();
    Sanctum::actingAs($this->psychologist);
    $this->postJson("/api/events/{$this->event->id}/review", ['decision' => 'rejected'])
        ->assertOk()->assertJsonPath('client_id', null)->assertJsonPath('client_note', null)
        ->assertJsonPath('booking_status', null)->assertJsonPath('is_booked', false);
    Sanctum::actingAs($this->otherClient);
    $this->getJson('/api/events')->assertOk()->assertJsonCount(1);
    $this->postJson("/api/events/{$this->event->id}/signup")->assertOk()
        ->assertJsonPath('client_id', $this->otherClient->id)->assertJsonPath('booking_status', 'pending');
});

it('allows only the owning psychologist to review a booking', function () {
    Sanctum::actingAs($this->client);
    $this->postJson("/api/events/{$this->event->id}/signup")->assertOk();
    $this->postJson("/api/events/{$this->event->id}/review", ['decision' => 'approved'])->assertForbidden();
    $other = Psychologist::create([
        'name' => 'Cits', 'email' => 'other@example.com',
        'password' => 'password', 'specialization' => 'Konsultācijas',
    ]);
    Sanctum::actingAs($other);
    $this->postJson("/api/events/{$this->event->id}/review", ['decision' => 'approved'])->assertForbidden();
    $this->postJson("/api/events/{$this->event->id}/signup")->assertForbidden();
    Sanctum::actingAs($this->psychologist);
    $this->postJson("/api/events/{$this->event->id}/review", ['decision' => 'invalid'])->assertUnprocessable();
    expect($this->event->fresh()->booking_status)->toBe('pending');
});
