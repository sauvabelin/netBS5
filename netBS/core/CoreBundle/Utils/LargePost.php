<?php

declare(strict_types=1);

namespace NetBS\CoreBundle\Utils;

use Symfony\Component\HttpFoundation\Request;

/**
 * PHP drops every form field after the 1000th (max_input_vars) without an error. So a page
 * posts a selection, or a form with many rows, as JSON in a single field.
 */
final class LargePost
{
    /** The field that assets/lib/pack_form.js puts a whole form in. */
    private const PACKED = '_packed';

    /** @return list<int|string> a selection posted by modal_controller.js or dynamic_list_controller.js */
    public static function ids(Request $request, string $field): array
    {
        $ids = $request->request->all()[$field] ?? [];
        if (is_string($ids)) {
            $ids = json_decode($ids, true);
        }

        return is_array($ids) ? array_values(array_filter($ids, fn ($id) => is_int($id) || is_string($id))) : [];
    }

    /** Puts the fields of a packed form back in the request, as PHP would have read them. */
    public static function unpack(Request $request): void
    {
        $packed = $request->request->all()[self::PACKED] ?? null;
        if (!is_string($packed)) {
            return;
        }

        $fields = [];
        foreach (json_decode($packed, true) ?: [] as [$name, $value]) {
            preg_match_all('/[^\[\]]+|\[\]/', (string) $name, $keys);
            $target = &$fields;
            foreach ($keys[0] as $key) {
                if (!is_array($target)) {
                    $target = [];
                }
                if ($key === '[]') {
                    $target = &$target[];
                } else {
                    $target = &$target[$key];
                }
            }
            $target = (string) $value;
            unset($target);
        }
        $request->request->replace($fields);
    }
}
