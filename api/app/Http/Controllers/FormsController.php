<?php

namespace App\Http\Controllers;

use App\Support\Forms\FormSchema;
use App\Support\Sync\SyncSeqLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A clinic's own specialty forms (docs/design-phase-2-4.md, P6; screen 28),
 * online only, like adding staff:
 *
 * - POST /api/forms publishes a form: a new clinic template, or a new
 *   version of one, current from now on. The definition is checked here
 *   (App\Support\Forms\FormSchema, the same rules as the device's builder,
 *   and a key once given to a field keeps that field's type in every later
 *   version); publish_form(jsonb)
 *   (2026_09_12_000095_add_form_publishing.php) checks the caller is an
 *   active owner and writes the rows, an audit row and their ledger rows.
 * - POST /api/forms/{template}/archive archives one, refused while a doctor
 *   still fills it.
 *
 * Both answer a refusal of who may call exactly like a route that does not
 * exist (404), as StaffController does. The response carries the written
 * rows, for the calling device to store at once; every other device pulls
 * them through the ledger rows.
 */
class FormsController extends Controller
{
    public function publish(Request $request): JsonResponse
    {
        if ($request->attributes->get('device_id') === null) {
            return $this->notFound();
        }
        $input = $request->validate([
            'template_id' => ['required', 'uuid'],
            'definition_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:80'],
            'schema' => ['required', 'array'],
        ]);
        $schema = $request->input('schema');
        if (FormSchema::definitionProblem($schema, system: false) !== null) {
            return $this->invalid();
        }
        // The clinic's sync lock first, the one publish_form() takes: two publishes of one form
        // cannot both pass the key check against versions the other is about to add.
        SyncSeqLock::acquire();
        if (! $this->keepsKeyTypes($input['template_id'], $schema)) {
            return $this->invalid();
        }
        $result = $this->call('publish_form', [
            'template_id' => strtolower($input['template_id']),
            'definition_id' => strtolower($input['definition_id']),
            'name' => trim($input['name']),
            'schema' => $schema,
            'audit_id' => (string) Str::uuid(),
        ]);
        if (! $result['ok']) {
            return match ($result['reason']) {
                'invalid_payload' => $this->invalid(),
                'archived' => response()->json(['error' => 'form_archived', 'message' => 'النموذج ده اتشال'], Response::HTTP_CONFLICT),
                default => $this->notFound(),
            };
        }

        return response()->json([
            'specialty_template' => $result['specialty_template'],
            'form_definitions' => $result['form_definitions'],
        ], Response::HTTP_CREATED);
    }

    public function archive(Request $request, string $template): JsonResponse
    {
        if ($request->attributes->get('device_id') === null || ! Str::isUuid($template)) {
            return $this->notFound();
        }
        SyncSeqLock::acquire();
        $result = $this->call('archive_form', ['template_id' => strtolower($template), 'audit_id' => (string) Str::uuid()]);
        if (! $result['ok']) {
            return match ($result['reason']) {
                'in_use' => response()->json(['error' => 'form_in_use',
                    'message' => 'فيه دكتور لسه بيستخدم النموذج ده'], Response::HTTP_CONFLICT),
                'invalid_payload' => $this->invalid(),
                default => $this->notFound(),
            };
        }

        return response()->json(['specialty_template' => $result['specialty_template']]);
    }

    /**
     * A key keeps its type across a template's versions: an answer written
     * with an earlier version is read by the same field. A template this
     * clinic cannot see has none to compare (the function refuses it).
     */
    private function keepsKeyTypes(string $templateId, array $schema): bool
    {
        $earlier = [];
        foreach (DB::table('form_definitions')->where('template_id', strtolower($templateId))->pluck('schema') as $stored) {
            foreach ((json_decode($stored, true)['fields'] ?? []) as $field) {
                if (isset($field['key'], $field['type'])) {
                    $earlier[$field['key']][] = $field['type'];
                }
            }
        }
        foreach ($schema['fields'] as $field) {
            foreach ($earlier[$field['key']] ?? [] as $type) {
                if ($type !== $field['type']) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function call(string $function, array $payload): array
    {
        // A savepoint, so a refusal leaves the request's own transaction usable.
        $row = DB::transaction(fn () => DB::selectOne("select {$function}(?::jsonb) as result",
            [json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]));

        return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
    }

    private function invalid(): JsonResponse
    {
        return response()->json(['error' => 'validation_failed', 'message' => 'بيانات غير صالحة'], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** The exact body of a route that does not exist (bootstrap/app.php). */
    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'لم يتم العثور على المورد'], Response::HTTP_NOT_FOUND);
    }
}
