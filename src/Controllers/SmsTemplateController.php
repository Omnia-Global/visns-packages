<?php

namespace Visnsstudio\VisnsPackages\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Visnsstudio\VisnsPackages\Models\SmsTemplate;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;
use Visnsstudio\VisnsPackages\Support\SmsAccess;
use Visnsstudio\VisnsPackages\Support\SmsSegments;

/**
 * Canned SMS bodies.
 *
 * Reading is part of composing a message, so anyone with access gets the list.
 * Writing is administrative - a template is a thing the whole practice sends in
 * the practice's name - so it needs manage.
 *
 * Deliberately no placeholder engine. A templated SMS gets edited before it is
 * sent anyway, and a merge field that silently resolved to an empty string in a
 * client's text would be worse than no template at all.
 *
 * ## Whose templates (4.34.0)
 *
 * Three protected hooks, mirroring SmsCampaignController's, and every action
 * goes through them:
 *
 *   templateQuery()       the templates this controller lists and edits (the
 *                         house's); one outside it is the same 404 as one
 *                         that never existed
 *   templateOwner()       what a new template is stamped with (the house)
 *   mayManageTemplates()  who may write, and see inactive ones (Messaging
 *                         Manage)
 *
 * So a host gives a client their own templates by extending this class and
 * pointing the hooks at that client; the house's routes keep exactly what they
 * had.
 */
class SmsTemplateController extends \App\Http\Controllers\Controller
{
    /* ---------------------------------------------------------------------
     | Scoping hooks - see the class docblock
     | ------------------------------------------------------------------- */

    /**
     * The templates this controller may list and act on: the house's. A
     * client's own (client_id set) belong to the host application's screen for
     * that client, not to the practice's.
     */
    protected function templateQuery(Request $request): Builder
    {
        return SmsTemplate::query()->house();
    }

    /**
     * What a new template is stamped with. The house's is `client_id` null,
     * when the 4.19.0 column exists at all.
     *
     * @return array<string, mixed>
     */
    protected function templateOwner(Request $request): array
    {
        return SchemaColumns::has((new SmsTemplate())->getTable(), 'client_id')
            ? ['client_id' => null]
            : [];
    }

    /**
     * May this caller write templates (and see the inactive ones)?
     */
    protected function mayManageTemplates(Request $request): bool
    {
        return SmsAccess::manages($request->user());
    }

    /**
     * Every active template, in the order the practice arranged them.
     *
     * Administrators see the inactive ones too, because otherwise a template
     * they just deactivated would vanish from the screen they deactivated it on.
     */
    public function index(Request $request)
    {
        $manages = $this->mayManageTemplates($request);

        $query = $this->templateQuery($request);

        if (! $manages || ! $request->boolean('include_inactive')) {
            $query->where('active', true);
        }

        $templates = $query
            ->orderBy('sort')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $templates->map(fn (SmsTemplate $t) => $this->row($t))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $this->requireManage($request);

        $data = $this->validated($request);

        // The owner through forceFill, never from the request: whose template
        // this is is the hook's answer, not something a caller can post.
        $template = new SmsTemplate();

        $template->forceFill([
            'name' => $data['name'],
            'body' => $data['body'],
            'active' => $data['active'] ?? true,
            'sort' => $data['sort'] ?? 0,
        ] + $this->templateOwner($request))->save();

        return response()->json($this->row($template), 201);
    }

    public function update(Request $request, $id)
    {
        $this->requireManage($request);

        $template = $this->templateQuery($request)->find($id);

        if ($template === null) {
            abort(404, 'Not found.');
        }

        $data = $this->validated($request);

        foreach (['name', 'body', 'active', 'sort'] as $field) {
            if (array_key_exists($field, $data)) {
                $template->{$field} = $data[$field];
            }
        }

        $template->save();

        return response()->json($this->row($template));
    }

    /**
     * Soft delete: a retired template is worth being able to bring back, and a
     * hard delete from an admin screen is the mistake that gets noticed a week
     * later.
     */
    public function destroy(Request $request, $id)
    {
        $this->requireManage($request);

        $template = $this->templateQuery($request)->find($id);

        if ($template === null) {
            abort(404, 'Not found.');
        }

        $template->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SmsTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'body' => $template->body,
            'active' => (bool) $template->active,
            'sort' => (int) $template->sort,
            // "1 text" / "2 texts" (4.34.0), so no screen counts segments.
            'segments_label' => $this->segmentsLabel((string) $template->body),
        ];
    }

    private function segmentsLabel(string $body): string
    {
        $segments = SmsSegments::count($body);

        return sprintf('%d %s', $segments, $segments === 1 ? 'text' : 'texts');
    }

    private function requireManage(Request $request): void
    {
        if (! $this->mayManageTemplates($request)) {
            abort(403, 'Only a messaging administrator can change templates.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $max = (int) ModuleConfig::get('messaging.max_body_length', 1600);

        return $request->validate([
            'name' => [$request->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:191'],
            'body' => [$request->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:' . ($max > 0 ? $max : 1600)],
            'active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer'],
        ]);
    }
}
