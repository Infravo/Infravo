<?php

namespace App\Mcp\Tools;

use App\Api\ApiAccess;
use App\Api\RecordService;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Base of the Infravo tools: visibility by token ability and uniform error output. */
abstract class InfravoTool extends Tool
{
    /** Token ability without which the tool is not offered: read, write or delete. */
    protected function ability(): string
    {
        return 'read';
    }

    public function shouldRegister(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ApiAccess::enabled() && ApiAccess::userMayUse($user) && $user->tokenCan($this->ability());
    }

    protected function records(): RecordService
    {
        return app(RecordService::class);
    }

    /** @param Closure(User): mixed $callback */
    protected function respond(Closure $callback): Response
    {
        $user = auth()->user();
        if (! $user instanceof User || ! ApiAccess::enabled() || ! ApiAccess::userMayUse($user)) {
            return Response::error('Not signed in, or the API is not enabled.');
        }
        try {
            return Response::json($callback($user));
        } catch (ValidationException $exception) {
            return Response::error('Validation error: '.json_encode($exception->errors(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (AuthorizationException $exception) {
            return Response::error('Not authorized for this action.');
        } catch (ModelNotFoundException) {
            return Response::error('Record not found.');
        } catch (HttpExceptionInterface $exception) {
            return Response::error($exception->getMessage() !== '' ? $exception->getMessage() : 'Request not possible (status '.$exception->getStatusCode().').');
        }
    }
}
