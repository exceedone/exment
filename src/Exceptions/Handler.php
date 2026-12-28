<?php

namespace Exceedone\Exment\Exceptions;

use Laravel\Passport\Exceptions\AuthenticationException as PassportAuthenticationException;
use Laravel\Passport\Exceptions\OAuthServerException;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueOAuthServerException;
use Throwable;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Session\TokenMismatchException;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     */
    protected $dontFlash = [
        'password',
        'password_confirmation',
    ];

    /**
     * Report or log an exception.
     *
     * @param Throwable $exception
     * @return void
     */
    public function report(Throwable $exception)
    {
        // Passport 13 wraps the exception of league/oauth2-server in an HttpResponseException, which Laravel never
        // reports: report the exception it wraps (as with Passport 12), so that OAuth errors are still logged
        if ($exception instanceof OAuthServerException && $exception->getPrevious() instanceof LeagueOAuthServerException) {
            $exception = $exception->getPrevious();
        }

        // an xlsx export too large to be made, not started: expected, the user is told to use CSV (one warning line)
        if ($exception instanceof ExportTooLargeException) {
            if ($this->shouldReport($exception)) {
                $this->newLogger()->warning($exception->logMessage());
            }
            return;
        }

        // a table being prepared for a few seconds (created as physical): not a server error, the user is asked to try again
        if ($exception instanceof TableInitializingException) {
            if ($this->shouldReport($exception)) {
                $this->newLogger()->info($exception->logMessage());
            }
            return;
        }

        // an OAuth request the client got wrong (invalid_scope, invalid_client, ...): a warning, without the stack trace
        $oauthError = static::oauthClientError($exception);
        if ($oauthError !== null) {
            if ($this->shouldReport($exception)) {
                $this->newLogger()->warning('OAuthServerException: ' . $oauthError->getMessage(), array_filter([
                    'error' => $oauthError->getErrorType(),
                    'status' => $oauthError->getHttpStatusCode(),
                    'hint' => $oauthError->getHint(),
                ]));
            }
            return;
        }

        parent::report($exception);
    }

    /**
     * A command that ran out of memory in an xlsx export says to use CSV too.
     */
    public function renderForConsole($output, Throwable $e)
    {
        parent::renderForConsole($output, $e);
        if (!is_null($message = \Exceedone\Exment\Services\DataImportExport\ExportMemory::message($e))) {
            $output->writeln($message);
        }
    }

    /**
     * The OAuth error of the exception when the client caused it (an HTTP status 4xx), or null.
     *
     * @param Throwable $exception
     * @return LeagueOAuthServerException|null
     */
    public static function oauthClientError(Throwable $exception): ?LeagueOAuthServerException
    {
        // Passport wraps the exception of league/oauth2-server
        if ($exception instanceof OAuthServerException) {
            $exception = $exception->getPrevious();
        }
        if (!($exception instanceof LeagueOAuthServerException)) {
            return null;
        }
        $status = $exception->getHttpStatusCode();
        return ($status >= 400 && $status < 500) ? $exception : null;
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param Throwable $exception
     * @return \Symfony\Component\HttpFoundation\Response
     * @throws Throwable
     */
    public function render($request, Throwable $exception)
    {
        // begun by hand and rolled back by nobody: the session and the logs of this answer are written again
        TransactionRolledBackException::endAll();
        // the consent screen of OAuth asks the user to log in again (prompt=login): Passport has logged
        // the user out, and its exception would send them to the route "login", which Exment does not have
        if ($exception instanceof PassportAuthenticationException) {
            return redirect()->guest(admin_url('auth/login'));
        }

        /** @phpstan-ignore-next-line error() expects Exception, Throwable given */
        return \Exment::error($request, $exception, function ($request, $exception) {
            if ($exception instanceof OAuthServerException) {
                return response([
                    'message' => $exception->getMessage()], 401);
            }
            // hybrid storage (02 §16): a refused change (column change on a table that cannot take it, ...) is
            // reported to the user, not as a server error. A refused READ of a page keeps the default error page.
            // The answer is made in one place (Exment::storageRefusal, ISS00064 H-18).
            if (!is_null($refusal = \Exment::storageRefusal($request, $exception))) {
                return $refusal;
            }
            if ($request->expectsJson()) {
                if ($exception instanceof TokenMismatchException) {
                    return response()->json([
                        'message' => exmtrans('common.message.csrf_error')], 419);
                }
            }
            return parent::render($request, $exception);
        });
    }
}
