<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Controllers\CustomValueController;
use Exceedone\Exment\Controllers\ErrorController;
use Exceedone\Exment\Controllers\FileController;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The error page of Exment answers with the status of the error (a plugin page that is not
 * there: 404), the page itself stays the same.
 */
class ErrorPageStatusTest extends UnitTestBase
{
    public function testTheStatusOfTheError(): void
    {
        $this->assertSame(404, ErrorController::statusCode(new NotFoundHttpException()));
        $this->assertSame(403, ErrorController::statusCode(new HttpException(403)));
        $this->assertSame(404, ErrorController::statusCode(new ModelNotFoundException()));
        $this->assertSame(200, ErrorController::statusCode(new \RuntimeException('something')));
    }

    public function testTheErrorPageAnswersWithIt(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        // as the middleware of a request does
        $this->withViewErrors([]);
        $error = new \RuntimeException('something');
        $page = [CustomValueController::class, 'index'];
        $answers = [
            'not found' => [$page, new NotFoundHttpException('something'), 404],
            'a refusal' => [$page, new HttpException(403, 'something'), 403],
            'no such record' => [$page, new ModelNotFoundException('something'), 404],
            'an error of a page' => [$page, $error, 200],
            'an error where a file is sent' => [[FileController::class, 'download'], $error, 500],
            'not found where a file is sent' => [[FileController::class, 'download'], new NotFoundHttpException('something'), 404],
        ];
        foreach ($answers as $what => [[$class, $method], $exception, $status]) {
            $request = Request::create('/');
            $request->setRouteResolver(fn () => new \Illuminate\Routing\Route('GET', '/', ['uses' => "$class@$method", 'controller' => "$class@$method"]));
            $answer = (new ErrorController())->error($request, $exception);
            $this->assertSame($status, $answer->getStatusCode(), $what);
            $this->assertStringContainsString('something', (string) $answer->getContent(), $what);
        }
    }

    /** A page that fails, opened as a whole or by a link of the menu (pjax): the error page, with the status it had. */
    public function testAPageThatFails(): void
    {
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
        Route::get('error-page-status', function () {
            throw new \RuntimeException('something');
        })->middleware(['web', 'admin.pjax']);

        foreach ([[], ['X-PJAX' => 'true', 'X-PJAX-Container' => '#pjax-container']] as $headers) {
            $answer = $this->get('error-page-status', $headers);
            $this->assertSame(200, $answer->getStatusCode());
            $this->assertStringContainsString('something', (string) $answer->getContent());
            $this->assertStringContainsString(strval(exmtrans('error.header')), (string) $answer->getContent());
        }
    }
}
