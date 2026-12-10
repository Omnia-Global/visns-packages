<?php

namespace Visnsstudio\VisnsPackages\Tests\Fixtures\Messaging;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Visnsstudio\VisnsPackages\Controllers\SmsTemplateController;
use Visnsstudio\VisnsPackages\Models\SmsTemplate;

/**
 * What a host application's client portal does with the template screen
 * (4.34.0): extend it, point the hooks at one client. Client 7, whose people
 * may all manage their own templates.
 */
class ClientTemplateController extends SmsTemplateController
{
    public const CLIENT_ID = 7;

    protected function templateQuery(Request $request): Builder
    {
        return SmsTemplate::query()->forClient(self::CLIENT_ID);
    }

    protected function templateOwner(Request $request): array
    {
        return ['client_id' => self::CLIENT_ID];
    }

    protected function mayManageTemplates(Request $request): bool
    {
        return true;
    }
}
