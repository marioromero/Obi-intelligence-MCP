<?php

namespace App\Business;

use App\Context\BusinessContext;
use App\Context\ContextPage;
use App\Context\Metadata;
use App\Context\Section;
use App\Http\Middleware\AuthenticateMcp;
use App\Models\PilotUser;
use App\Pilot\PilotMode;
use App\Query\ReadAdapter;
use App\Query\SelectGuard;
use App\Registry\Installation;
use App\Registry\SourceAccess;
use App\Support\OAuthMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class BusinessService
{
    private const ERRORS = [
        'AUTH_REQUIRED' => 401, 'FORBIDDEN' => 403, 'CONTEXT_STALE' => 409, 'INVALID_INPUT' => 422,
        'SQL_DENIED' => 422, 'RESULT_LIMIT' => 422, 'TIMEOUT' => 504, 'RATE_LIMIT' => 429,
        'SOURCE_UNAVAILABLE' => 503, 'INTERNAL_ERROR' => 500,
    ];

    public function __construct(private AuthenticateMcp $auth, private SourceAccess $access, private BusinessContext $context, private ReadAdapter $reader, private Audit $audit) {}

    public static function enabled(): bool
    {
        return Installation::enabled() || PilotMode::enabled()
            || (app()->environment('testing') && config('obi.business_enabled') === true && OAuthMode::enabled());
    }

    /** @return array{int,array} */
    public function run(Request $request, bool $query, #[\SensitiveParameter] array $args): array
    {
        $id = (string) Str::uuid();
        $start = hrtime(true);
        $fingerprint = null;
        $reserved = false;
        $data = [];
        $status = 'OK';
        try {
            if (! self::enabled()) {
                throw new AuthorizationException;
            }
            $user = $this->auth->verifyOAuth($request);
            if (! $user instanceof PilotUser) {
                throw new RuntimeException($user->getStatusCode() === 401 ? 'AUTH_REQUIRED' : 'FORBIDDEN');
            }
            $scope = $this->access->scope($request);
            $source = $args['source_id'] ?? null;
            $visible = in_array($source, array_column($scope['sources'], 'id'), true);
            $allowed = $this->audit->reserve($id, $scope, $visible ? $source : null, $query ? 'execute_query' : 'get_business_context');
            $reserved = true;
            if (! $allowed) {
                throw new RuntimeException('RATE_LIMIT');
            }
            $section = $this->validate($query, $args);
            if ($source !== null && ! $visible) {
                throw new AuthorizationException;
            }
            $context = $this->context->read($request, $source, Section::All, $args['context_version'] ?? null);
            $v2 = ($context['schema'] ?? 1) === 2;
            if ($source !== null && $v2 !== Installation::analytics()) {
                throw new RuntimeException('CONTEXT_STALE');
            }
            if ($query) {
                if (! $v2 && isset($args['page_offset'])) {
                    throw new RuntimeException('INVALID_INPUT');
                }
                [$template] = SelectGuard::compile($args['sql'], $context['tables'], $v2);
                $fingerprint = hash('sha256', preg_replace('/[0-9]+/', '?', $template));
                $result = $this->reader->query($request, $source, $args['context_version'], $args['sql'], (int) ($args['page_offset'] ?? 0));
                $data = $this->envelope($id, $context, $result, (int) ($args['page_offset'] ?? 0));
            } else {
                if (! $v2 && $section === Section::Semantics) {
                    unset($context['tables'],$context['relationships']);
                } elseif (! $v2 && $section === Section::Structure) {
                    unset($context['metrics'],$context['dates'],$context['states']);
                }
                $data = ['request_id' => $id] + ContextPage::render($context, $args);
                if ($source !== null && ! $v2) {
                    $data['capabilities'] = ['single_select' => true, 'parameters' => false, 'sql_max_bytes' => 65536, 'content_is_data' => true];
                }
                if (strlen(json_encode($data, JSON_THROW_ON_ERROR)) > Metadata::MAX_BYTES) {
                    throw new RuntimeException('RESULT_LIMIT');
                }
            }
        } catch (AuthorizationException) {
            $status = 'FORBIDDEN';
        } catch (Throwable $e) {
            $status = match ($e->getMessage()) {
                'CONTEXT_TOO_LARGE' => 'RESULT_LIMIT',
                default => isset(self::ERRORS[$e->getMessage()]) ? $e->getMessage() : 'INTERNAL_ERROR',
            };
        }
        if ($reserved) {
            try {
                $this->audit->finish($id, $status, $start, $fingerprint, $data);
            } catch (Throwable) {
                $status = 'INTERNAL_ERROR';
            }
        }
        if ($status === 'OK') {
            return [200, $data];
        }

        return [self::ERRORS[$status], ['error' => ['code' => $status, 'message' => str_replace('_', ' ', $status), 'request_id' => $id, 'retryable' => in_array($status, ['RATE_LIMIT', 'SOURCE_UNAVAILABLE', 'TIMEOUT'], true)]]];
    }

    private function validate(bool $query, array $args): Section
    {
        $fields = $query ? ['source_id', 'context_version', 'sql', 'page_offset'] : ['source_id', 'section', 'context_version', 'entity', 'topic', 'offset'];
        if (array_diff(array_keys($args), $fields) || ($query && ! isset($args['source_id'],$args['context_version'],$args['sql']))
            || ($args && ! isset($args['source_id'])) || (isset($args['offset']) && ! isset($args['context_version']))) {
            throw new RuntimeException('INVALID_INPUT');
        }
        foreach ($args as $key => $value) {
            if (in_array($key, ['offset', 'page_offset'], true)) {
                if ((! is_int($value) && ! is_string($value)) || ! preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/', (string) $value)) {
                    throw new RuntimeException('INVALID_INPUT');
                }

                continue;
            }
            if (! is_string($value) || $value === '' || (in_array($key, ['source_id', 'context_version'], true) && ! Str::isUuid($value))) {
                throw new RuntimeException('INVALID_INPUT');
            }
        }

        return Section::tryFrom($args['section'] ?? 'all') ?? throw new RuntimeException('INVALID_INPUT');
    }

    private function envelope(string $id, array $context, array $result, int $offset): array
    {
        $out = ['request_id' => $id, 'source_id' => $context['source_id'], 'context_version' => $context['context_version'],
            'executed_at' => now()->utc()->toIso8601String(), 'timezone' => $context['timezone'], 'elapsed_ms' => $result['duration_ms'],
            'columns' => $result['columns'], 'rows' => $result['rows'], 'truncated' => $result['truncated']];
        while (true) {
            $out['row_count'] = count($out['rows']);
            $out['warnings'] = $out['truncated'] ? ['DATA_ONLY', 'PARTIAL_RESULT_REFINE_QUERY'] : ['DATA_ONLY'];
            if (($context['schema'] ?? 1) === 2) {
                $out['session_timezone'] = '+00:00';
                $out['page_offset'] = $offset;
                $out['next_offset'] = null;
                if ($out['truncated']) {
                    if (! $out['rows']) {
                        throw new RuntimeException('RESULT_LIMIT');
                    }
                    if ($result['ordered']) {
                        $out['next_offset'] = $offset + count($out['rows']);
                        $out['warnings'] = ['DATA_ONLY', 'PARTIAL_REPEAT_SAME_SQL_WITH_NEXT_OFFSET', 'USE_UNIQUE_ORDER_AND_FIXED_CUTOFF'];
                    } else {
                        $out['warnings'] = ['DATA_ONLY', 'PARTIAL_RESTART_WITH_UNIQUE_ORDER_BY'];
                    }
                }
            }
            if (strlen(json_encode($out, JSON_THROW_ON_ERROR)) <= $context['limits']['bytes']) {
                return $out;
            }
            if (! $out['rows']) {
                throw new RuntimeException('RESULT_LIMIT');
            }
            array_pop($out['rows']);
            $out['truncated'] = true;
        }
    }
}
