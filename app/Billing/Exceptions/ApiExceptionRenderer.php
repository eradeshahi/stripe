<?php

namespace App\Billing\Exceptions;

use App\Http\Rules\TenantExists;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/** Renders every framework exception on /v1 and /webhooks in Stripe's error envelope. */
final class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('v1', 'v1/*', 'webhooks/*')) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => $this->validation($e),
            $e instanceof NotFoundHttpException && $e->getPrevious() instanceof ModelNotFoundException => $this->modelMissing($e->getPrevious()),
            $e instanceof ModelNotFoundException => $this->modelMissing($e),
            $e instanceof NotFoundHttpException => $this->envelope(404, "Unrecognized request URL ({$request->method()}: /{$request->path()}).", code: 'url_invalid'),
            $e instanceof MethodNotAllowedHttpException => $this->envelope(405, "Method {$request->method()} is not allowed for this URL.", code: 'method_not_allowed'),
            $e instanceof AuthenticationException => $this->envelope(401, 'Invalid or missing credentials.', code: 'api_key_invalid'),
            $e instanceof AuthorizationException => $this->envelope(403, $e->getMessage() ?: 'This action is forbidden.', code: 'api_key_permission_denied'),
            $e instanceof TooManyRequestsHttpException => $this->envelope(429, 'Too many requests hit the API too quickly.', code: 'rate_limit'),
            $e instanceof HttpExceptionInterface => $this->envelope($e->getStatusCode(), $e->getMessage() ?: 'The request could not be completed.'),
            default => $this->envelope(
                500,
                config('app.debug') ? $e->getMessage() : 'An unexpected error occurred. Contact support and include the Request-Id header.',
                'api_error',
            ),
        };
    }

    private function validation(ValidationException $e): JsonResponse
    {
        $errors = $e->validator->errors();
        $param = array_key_first($errors->messages());
        $failed = array_keys($e->validator->failed()[$param] ?? []);

        return $this->envelope(
            400,
            $errors->first(),
            param: $param,
            code: match (true) {
                in_array('Required', $failed, true) => 'parameter_missing',
                in_array(TenantExists::class, $failed, true) => 'resource_missing',
                default => 'parameter_invalid',
            },
        );
    }

    private function modelMissing(ModelNotFoundException $e): JsonResponse
    {
        $name = Str::snake(class_basename($e->getModel()), ' ');
        $id = implode(', ', $e->getIds());

        return $this->envelope(404, "No such {$name}: '{$id}'", code: 'resource_missing');
    }

    private function envelope(int $status, string $message, string $type = 'invalid_request_error', ?string $param = null, ?string $code = null): JsonResponse
    {
        return response()->json([
            'error' => array_filter(
                ['type' => $type, 'code' => $code, 'message' => $message, 'param' => $param],
                fn ($value) => $value !== null,
            ),
        ], $status, options: JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
