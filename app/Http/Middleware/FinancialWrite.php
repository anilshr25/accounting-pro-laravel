<?php

namespace App\Http\Middleware;

use App\Repositories\FinancialRequestRepository;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class FinancialWrite
{
    public function __construct(private readonly FinancialRequestRepository $requests) {}

    public function handle(Request $request, Closure $next, string $document): Response
    {
        $token = $request->header('Idempotency-Key');
        $revision = $request->input('revision');
        if ($token !== null && ! preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $token)) {
            return response()->json(['message' => 'Invalid Idempotency-Key.'], 422);
        }
        $id = $request->route('id');
        if ($id !== null && $revision === null) {
            return response()->json(['message' => 'Document revision is required. Refresh before saving.'], 422);
        }
        if ($revision !== null && ((! is_int($revision) && ! is_string($revision))
            || ! filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            return response()->json(['message' => 'Invalid revision.'], 422);
        }

        if ($token === null && $id === null) {
            return $next($request);
        }
        $actor = $request->is('api/mobile/*')
            ? $request->user('sanctum')
            : (auth('owner')->user() ?? auth('user')->user());
        abort_unless($actor, 401);
        $key = $token === null ? null : hash('sha256', get_class($actor).'|'.$actor->getAuthIdentifier().'|'.$token);
        $fingerprint = hash('sha256', json_encode([$request->method(), $request->path(), $this->canonical($request->all())], JSON_THROW_ON_ERROR));

        // Prune in bounded batches outside the posting transaction.
        if ($key && random_int(1, 100) === 1) {
            $this->requests->prune();
        }

        return DB::transaction(function () use ($request, $next, $key, $fingerprint, $id, $document, $revision) {
            if ($key && ($previous = $this->requests->claim($key, $fingerprint))) {
                if ($previous->fingerprint !== $fingerprint) {
                    return response()->json(['message' => 'Idempotency key already used for a different request.'], 409);
                }
                [$status,$body] = json_decode(Crypt::decryptString($previous->response), true, flags: JSON_THROW_ON_ERROR);

                return response($body, $status, ['Content-Type' => 'application/json', 'Idempotency-Replayed' => 'true']);
            }
            if ($id !== null && ! $this->requests->advance($document, (int) $id, (int) $revision)) {
                throw new HttpResponseException(response()->json(['message' => 'Document changed or no longer exists. Refresh before saving.'], 409));
            }
            $response = $next($request);
            if (! $response->isSuccessful()) {
                // The routing pipeline can render a nested deadlock before it reaches
                // the outer transaction. Preserve its cause so Laravel retries the whole write.
                if (($response->exception ?? null) instanceof DeadlockException) {
                    throw $response->exception;
                }
                throw new HttpResponseException($response);
            }
            if ($key) {
                $this->requests->complete($key, Crypt::encryptString(json_encode([$response->getStatusCode(), $response->getContent()], JSON_THROW_ON_ERROR)));
            }

            return $response;
        }, 3);
    }

    private function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonical($value);
            }
        }

        return $data;
    }
}
