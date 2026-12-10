<?php

namespace Visnsstudio\VisnsPackages\Tests\Platform\Messaging;

use Illuminate\Support\Facades\Route;
use Visnsstudio\VisnsPackages\Models\SmsTemplate;
use Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging\ClientTemplateController;

/**
 * Templates through SmsTemplateController's hooks (4.34.0): the house's routes
 * keep exactly what they had, and a host that points the hooks at one client
 * gets that client's templates and nobody else's.
 */
class MessagingTemplateScopeTest extends MessagingTestCase
{
    private const CLIENT = ClientTemplateController::CLIENT_ID;

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('client7/templates', [ClientTemplateController::class, 'index']);
        Route::post('client7/templates', [ClientTemplateController::class, 'store']);
        Route::put('client7/templates/{id}', [ClientTemplateController::class, 'update']);
        Route::delete('client7/templates/{id}', [ClientTemplateController::class, 'destroy']);
    }

    private function template(string $name, ?int $clientId = null, string $body = 'Hello'): SmsTemplate
    {
        $template = new SmsTemplate();
        $template->forceFill(['name' => $name, 'body' => $body, 'client_id' => $clientId])->save();

        return $template;
    }

    public function test_the_house_routes_list_and_write_only_the_house_templates(): void
    {
        $this->template('House one');
        $client = $this->template('Acme only', self::CLIENT);

        $admin = $this->admin();

        $this->actingAs($admin)
            ->getJson(self::BASE . '/templates')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['House one'])
            ->assertJsonPath('data.0.segments_label', '1 text');

        $this->putJson(self::BASE . '/templates/' . $client->id, ['name' => 'Mine now'])->assertNotFound();
        $this->deleteJson(self::BASE . '/templates/' . $client->id)->assertNotFound();

        $id = $this->postJson(self::BASE . '/templates', ['name' => 'New', 'body' => str_repeat('a', 161)])
            ->assertStatus(201)
            ->assertJsonPath('segments_label', '2 texts')
            ->json('id');

        $this->assertNull(SmsTemplate::query()->findOrFail($id)->client_id);
        $this->assertSame('Acme only', $client->fresh()->name);
    }

    public function test_a_member_still_cannot_write_on_the_house_routes(): void
    {
        $this->actingAs($this->member())
            ->postJson(self::BASE . '/templates', ['name' => 'Mine', 'body' => 'Hello'])
            ->assertStatus(403);
    }

    public function test_a_client_sees_and_writes_only_its_own_templates(): void
    {
        $house = $this->template('House one');
        $other = $this->template('Another client', 8);
        $mine = $this->template('Acme one', self::CLIENT);

        $this->getJson('client7/templates')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Acme one']);

        foreach ([$house, $other] as $template) {
            $this->putJson('client7/templates/' . $template->id, ['name' => 'Taken'])->assertNotFound();
            $this->deleteJson('client7/templates/' . $template->id)->assertNotFound();
        }

        $this->putJson('client7/templates/' . $mine->id, ['name' => 'Acme renamed'])
            ->assertOk()
            ->assertJsonPath('name', 'Acme renamed');

        // The owner is the hook's answer, whatever the request says.
        $id = $this->postJson('client7/templates', ['name' => 'Acme two', 'body' => 'Hi', 'client_id' => 99])
            ->assertStatus(201)
            ->json('id');

        $this->assertSame(self::CLIENT, (int) SmsTemplate::query()->findOrFail($id)->client_id);

        $this->deleteJson('client7/templates/' . $mine->id)->assertNoContent();
        $this->assertSame('House one', $house->fresh()->name);
    }
}
