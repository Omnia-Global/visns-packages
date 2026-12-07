<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Vault;

use Visnsstudio\VisnsPackages\Controllers\VaultController;
use Visnsstudio\VisnsPackages\Models\VaultAccessLog;
use Visnsstudio\VisnsPackages\Models\VaultEntry;

/**
 * Payment card entries: what is stored encrypted, what a list may carry, the
 * three-state secrets on update, the reveal, and the logins-only flag a host
 * sets for callers (extension, mobile) that must never see a card.
 */
class VaultCardsTest extends VaultEntriesTestSupport
{
    /** A Luhn-valid Visa test number. */
    private const VISA = '4111 1111 1111 1111';

    private function createCard($user, array $overrides = []): array
    {
        return $this->actingAs($user)
            ->postJson('/ajax/vault', array_merge([
                'title' => 'Company Visa',
                'type' => 'card',
                'card_holder' => 'Omnia Global',
                'card_number' => self::VISA,
                'card_expiry' => '3/2030',
                'card_cvv' => '123',
                'password' => '4321',
                'visibility' => 'private',
            ], $overrides))
            ->assertCreated()
            ->json();
    }

    private function confirm($user): void
    {
        $this->actingAs($user)
            ->postJson('/ajax/vault/confirm-password', ['password' => 'correct-horse'])
            ->assertNoContent();
    }

    public function test_a_card_is_created_with_derived_fields_and_no_secrets_in_the_payload(): void
    {
        $json = $this->createCard($this->member());

        $this->assertSame('card', $json['type']);
        $this->assertSame('visa', $json['card_brand']);
        $this->assertSame('1111', $json['card_last4']);
        $this->assertSame('03/30', $json['card_expiry']);
        $this->assertSame('Omnia Global', $json['card_holder']);
        $this->assertTrue($json['has_card_number']);
        $this->assertTrue($json['has_card_cvv']);
        $this->assertFalse($json['card_expired']);
        $this->assertArrayNotHasKey('card_number', $json);
        $this->assertArrayNotHasKey('card_cvv', $json);
    }

    public function test_the_number_and_cvv_are_encrypted_on_disk(): void
    {
        $json = $this->createCard($this->member());
        $row = $this->rawRow($json['id']);

        $this->assertStringNotContainsString('4111111111111111', (string) $row->card_number);
        $this->assertNotSame('123', $row->card_cvv);

        $entry = VaultEntry::find($json['id']);
        $this->assertSame('4111111111111111', $entry->card_number);
        $this->assertSame('123', $entry->card_cvv);
    }

    public function test_a_mistyped_number_cvv_or_expiry_is_refused(): void
    {
        $this->actingAs($this->member())
            ->postJson('/ajax/vault', [
                'title' => 'Bad card',
                'type' => 'card',
                'card_number' => '4111 1111 1111 1112',
                'card_cvv' => '12',
                'card_expiry' => '13/30',
                'visibility' => 'private',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['card_number', 'card_cvv', 'card_expiry']);
    }

    public function test_an_expired_card_is_flagged(): void
    {
        $json = $this->createCard($this->member(), ['card_expiry' => '01/20']);

        $this->assertTrue($json['card_expired']);
    }

    public function test_the_list_carries_no_card_secret_and_filters_by_type(): void
    {
        $member = $this->member();
        $this->createCard($member);
        $this->entryFor($member);

        $all = $this->actingAs($member)->getJson('/ajax/vault')->assertOk()->json('data');
        $this->assertCount(2, $all);

        foreach ($all as $row) {
            $this->assertArrayNotHasKey('card_number', $row);
            $this->assertArrayNotHasKey('card_cvv', $row);
        }

        $cards = $this->actingAs($member)->getJson('/ajax/vault?type=card')->json('data');
        $this->assertCount(1, $cards);
        $this->assertSame('card', $cards[0]['type']);

        $logins = $this->actingAs($member)->getJson('/ajax/vault?type=login')->json('data');
        $this->assertCount(1, $logins);
        $this->assertSame('login', $logins[0]['type']);
    }

    public function test_update_keeps_absent_secrets_clears_blank_ones_and_rederives_last4(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);

        // Absent: kept.
        $this->actingAs($member)
            ->putJson('/ajax/vault/' . $json['id'], ['title' => 'Renamed'])
            ->assertOk();

        $entry = VaultEntry::find($json['id']);
        $this->assertSame('4111111111111111', $entry->card_number);
        $this->assertSame('123', $entry->card_cvv);
        $this->assertSame('Omnia Global', $entry->card_holder);

        // Replaced and cleared.
        $this->actingAs($member)
            ->putJson('/ajax/vault/' . $json['id'], [
                'title' => 'Renamed',
                'card_number' => '5555555555554444',
                'card_cvv' => '',
            ])
            ->assertOk()
            ->assertJsonPath('card_last4', '4444')
            ->assertJsonPath('card_brand', 'mastercard')
            ->assertJsonPath('has_card_cvv', false);
    }

    public function test_switching_a_card_to_a_login_clears_every_card_field(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);

        $this->actingAs($member)
            ->putJson('/ajax/vault/' . $json['id'], ['title' => 'Now a login', 'type' => 'login'])
            ->assertOk()
            ->assertJsonPath('type', 'login')
            ->assertJsonPath('card_last4', null);

        $row = $this->rawRow($json['id']);
        $this->assertNull($row->card_number);
        $this->assertNull($row->card_cvv);
    }

    public function test_reveal_hands_over_the_card_and_logs_reveal_card(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);
        $this->confirm($member);

        $this->actingAs($member)
            ->postJson('/ajax/vault/' . $json['id'] . '/reveal')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('card_number', '4111111111111111')
            ->assertJsonPath('card_cvv', '123')
            ->assertJsonPath('password', '4321');

        $this->assertSame(
            'reveal_card',
            VaultAccessLog::where('vault_entry_id', $json['id'])->latest('id')->value('action')
        );
    }

    public function test_a_login_reveal_still_says_reveal_password_and_has_no_card_fields(): void
    {
        $admin = $this->admin();
        $entry = $this->entryFor($admin);
        $this->confirm($admin);

        $this->actingAs($admin)
            ->postJson('/ajax/vault/' . $entry->id . '/reveal')
            ->assertOk()
            ->assertJsonPath('password', 'hunter2')
            ->assertExactJson(['password' => 'hunter2']);

        $this->assertSame('reveal_password', VaultAccessLog::latest('id')->value('action'));
    }

    public function test_the_card_holder_is_searchable(): void
    {
        $member = $this->member();
        $this->createCard($member, ['card_holder' => 'Jane Cardholder']);

        $this->assertCount(
            1,
            $this->actingAs($member)->getJson('/ajax/vault?search=Cardholder')->json('data')
        );
    }

    public function test_reencrypt_rewrites_the_card_secrets_too(): void
    {
        $json = $this->createCard($this->member());
        $before = $this->rawRow($json['id']);

        $this->artisan('vault:reencrypt')->assertExitCode(0);

        $after = $this->rawRow($json['id']);

        // A column left out of the command would keep its old ciphertext and
        // be unreadable once the old APP_KEY is dropped.
        $this->assertNotSame($before->card_number, $after->card_number);
        $this->assertNotSame($before->card_cvv, $after->card_cvv);

        $fresh = VaultEntry::find($json['id']);
        $this->assertSame('4111111111111111', $fresh->card_number);
        $this->assertSame('123', $fresh->card_cvv);
    }

    public function test_a_logins_only_caller_cannot_see_list_or_reveal_a_card(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);
        $this->entryFor($member);
        $this->confirm($member);

        $this->app['router']->pushMiddlewareToGroup('web', LoginsOnlyForTest::class);

        $list = $this->actingAs($member)->getJson('/ajax/vault')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame('login', $list[0]['type']);

        $this->actingAs($member)->getJson('/ajax/vault/' . $json['id'])->assertNotFound();
        $this->actingAs($member)->postJson('/ajax/vault/' . $json['id'] . '/reveal')->assertNotFound();
    }

    public function test_a_card_reveal_gate_refusal_is_answered_and_nothing_is_logged(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);
        $this->confirm($member);
        $before = VaultAccessLog::where('vault_entry_id', $json['id'])->count();

        config(['visns-packages.vault.card_reveal_gate' => RefusingCardGateForTest::class]);

        $this->actingAs($member)
            ->postJson('/ajax/vault/' . $json['id'] . '/reveal')
            ->assertStatus(428)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('confirm', true)
            ->assertJsonMissingPath('card_number');

        $this->assertSame($before, VaultAccessLog::where('vault_entry_id', $json['id'])->count());
    }

    public function test_a_card_reveal_gate_that_passes_lets_the_reveal_through(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);
        $this->confirm($member);

        config(['visns-packages.vault.card_reveal_gate' => PassingCardGateForTest::class]);

        $this->actingAs($member)
            ->postJson('/ajax/vault/' . $json['id'] . '/reveal')
            ->assertOk()
            ->assertJsonPath('card_number', '4111111111111111');
    }

    public function test_the_card_reveal_gate_does_not_touch_a_login(): void
    {
        $admin = $this->admin();
        $entry = $this->entryFor($admin);
        $this->confirm($admin);

        config(['visns-packages.vault.card_reveal_gate' => RefusingCardGateForTest::class]);

        $this->actingAs($admin)
            ->postJson('/ajax/vault/' . $entry->id . '/reveal')
            ->assertOk()
            ->assertExactJson(['password' => 'hunter2']);
    }

    public function test_an_unresolvable_card_reveal_gate_fails_closed(): void
    {
        $member = $this->member();
        $json = $this->createCard($member);
        $this->confirm($member);

        config(['visns-packages.vault.card_reveal_gate' => 'App\\Nope\\MissingGate']);

        $this->actingAs($member)
            ->postJson('/ajax/vault/' . $json['id'] . '/reveal')
            ->assertStatus(503)
            ->assertJsonMissingPath('card_number');
    }
}

/** A host gate that always asks for a step-up. */
class RefusingCardGateForTest
{
    public function __invoke($request, VaultEntry $entry)
    {
        return response()->json(['message' => 'Confirm it is you.', 'confirm' => true], 428);
    }
}

/** A host gate that is satisfied. */
class PassingCardGateForTest
{
    public function __invoke($request, VaultEntry $entry)
    {
        return null;
    }
}

/** Stands in for the host application's extension/mobile middleware. */
class LoginsOnlyForTest
{
    public function handle($request, \Closure $next)
    {
        $request->attributes->set(VaultController::LOGINS_ONLY_ATTRIBUTE, true);

        return $next($request);
    }
}
