<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use App\Traits\BelongsToOrganization;

class EmailTemplate extends Model
{
    use BelongsToOrganization;

    public $orgScopeIncludesGlobal = true;
    protected $fillable = [
        'uuid',
        'organization_id',
        'title',
        'content',
        'tags',
        'type',
        'event_type',
        'recipient_type',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'tags' => 'array',
        'recipient_type' => 'array',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Auto-generate UUID
     */
    protected static function booted()
    {
        static::creating(function ($model) {
            if (!$model->uuid) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Replace placeholders in the content with dynamic data.
     *
     * @param array $data
     * @return string
     */
    public function parseContent(array $data): string
    {
        return self::replacePlaceholders((string) $this->content, $data);
    }

    /**
     * Dollar-safe, conditional placeholder replacement helper.
     *
     * - Evaluates {{#if key}}...{{/if}} blocks (removes block if value is empty/null/missing)
     * - Removes table rows (<tr>...</tr>) whose only dynamic placeholder has an empty/null value
     * - Uses preg_replace_callback so '$' digits (e.g. $158.00) are NEVER treated as backreferences
     * - Strips preceding '$' when the value already starts with '$' (avoids $$158.00)
     * - Strips any leftover unmatched {{variable}} tags so raw placeholders are never sent
     */
    public static function replacePlaceholders(string $text, array $data): string
    {
        if ($text === '') {
            return '';
        }

        // Normalize keys to lowercase for case-insensitive lookup
        $normalized = [];
        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }
            $normalized[strtolower(trim((string) $key))] = $value === null ? '' : (string) $value;
        }

        $isFilled = static function (string $key) use ($normalized): bool {
            $k = strtolower(trim($key));
            if (!array_key_exists($k, $normalized)) {
                return false;
            }
            return trim($normalized[$k]) !== '';
        };

        // 1. Evaluate conditional blocks: {{#if var}}...{{else}}...{{/if}} and {{#if var}}...{{/if}}
        $text = preg_replace_callback(
            '/\{\{\s*#if\s+([a-zA-Z0-9_]+)\s*\}\}([\s\S]*?)\{\{\s*\/if\s*\}\}/i',
            static function (array $m) use ($isFilled): string {
                $condKey = $m[1];
                $inner = $m[2];
                $hasElse = preg_split('/\{\{\s*else\s*\}\}/i', $inner, 2);
                if (count($hasElse) === 2) {
                    return $isFilled($condKey) ? $hasElse[0] : $hasElse[1];
                }
                return $isFilled($condKey) ? $inner : '';
            },
            $text
        ) ?? $text;

        // 2. Remove <tr> rows that contain a single {{var}} placeholder whose value is empty/null/missing
        //    (e.g., <tr><td>Order Summary:</td><td>{{order_summary}}</td></tr>)
        $text = preg_replace_callback(
            '/<tr\b[^>]*>(?:(?!<\/tr>).)*?<\/tr>/si',
            static function (array $m) use ($isFilled): string {
                $row = $m[0];
                if (preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $row, $tagMatches)) {
                    $tags = array_unique($tagMatches[1]);
                    $anyFilled = false;
                    foreach ($tags as $tag) {
                        if ($isFilled($tag)) {
                            $anyFilled = true;
                            break;
                        }
                    }
                    if (!$anyFilled) {
                        return '';
                    }
                }
                return $row;
            },
            $text
        ) ?? $text;

        // 3. Dollar-safe replacement for ${{key}} and {{key}} (and single-brace {key} for known keys only)
        $text = preg_replace_callback(
            '/(\$)?\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            static function (array $m) use ($normalized): string {
                $dollarPrefix = $m[1] ?? '';
                $key = strtolower($m[2]);
                if (!array_key_exists($key, $normalized)) {
                    return '';
                }
                $val = $normalized[$key];
                if ($val === '') {
                    return '';
                }
                // Avoid double '$$' when value already starts with '$'
                if ($dollarPrefix === '$' && str_starts_with(ltrim($val), '$')) {
                    return $val;
                }
                return $dollarPrefix . $val;
            },
            $text
        ) ?? $text;

        // 4. Single-brace replacement ONLY for keys explicitly provided in $normalized (so CSS `{ color: red; }` is untouched)
        if (!empty($normalized)) {
            $text = preg_replace_callback(
                '/(\$)?\{\s*([a-zA-Z0-9_]+)\s*\}/',
                static function (array $m) use ($normalized): string {
                    $dollarPrefix = $m[1] ?? '';
                    $key = strtolower($m[2]);
                    if (!array_key_exists($key, $normalized)) {
                        return $m[0];
                    }
                    $val = $normalized[$key];
                    if ($val === '') {
                        return '';
                    }
                    if ($dollarPrefix === '$' && str_starts_with(ltrim($val), '$')) {
                        return $val;
                    }
                    return $dollarPrefix . $val;
                },
                $text
            ) ?? $text;
        }

        return $text;
    }
}
