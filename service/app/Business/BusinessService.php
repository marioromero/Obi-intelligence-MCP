<?php

namespace App\Business;

use App\Context\BusinessContext;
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
            $context = $this->context->read($request, $source, $section, $args['context_version'] ?? null);
            if ($query) {
                [$template] = SelectGuard::compile($args['sql'], $context['tables']);
                $fingerprint = hash('sha256', preg_replace('/[0-9]+/', '?', $template));
                $result = $this->reader->query($request, $source, $args['context_version'], $args['sql']);
                $data = $this->envelope($id, $context, $result);
            } else {
                $data = ['request_id' => $id] + $context;
                if ($source !== null) {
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
        $fields = $query ? ['source_id', 'context_version', 'sql'] : ['source_id', 'section'];
        if (array_diff(array_keys($args), $fields) || ($query && count($args) !== 3)
            || (isset($args['section']) && ! isset($args['source_id']))) {
            throw new RuntimeException('INVALID_INPUT');
        }
        foreach ($args as $key => $value) {
            if (! is_string($value) || $value === '' || (in_array($key, ['source_id', 'context_version'], true) && ! Str::isUuid($value))) {
                throw new RuntimeException('INVALID_INPUT');
            }
        }

        return Section::tryFrom($args['section'] ?? 'all') ?? throw new RuntimeException('INVALID_INPUT');
    }

    private function envelope(string $id, array $context, array $result): array
    {
        $out = ['request_id' => $id, 'source_id' => $context['source_id'], 'context_version' => $context['context_version'],
            'executed_at' => now()->utc()->toIso8601String(), 'timezone' => $context['timezone'], 'elapsed_ms' => $result['duration_ms'],
            'columns' => $result['columns'], 'rows' => $result['rows'], 'truncated' => $result['truncated']];
        while (true) {
            $out['row_count'] = count($out['rows']);
            $out['warnings'] = $out['truncated'] ? ['DATA_ONLY', 'PARTIAL_RESULT_REFINE_QUERY'] : ['DATA_ONLY'];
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
