<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Middleware\LogOperation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Revisionable\Revision;
use Exceedone\Exment\Services\AiVia;
use Exceedone\Exment\Services\LogManagement\LogWriter;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\OpensTablesToAi;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Auth\Database\OperationLog;
use Illuminate\Http\Request;

/**
 * What came through an AI is marked in the operation log and in the change history (ISS00150):
 * "mcp" (the MCP server of Exment), "ai" (an AI assistant that marks the request, or an AI tool of
 * the API that says so with X-Exment-Via). A request of the screens is never marked by a header.
 */
class AiViaTest extends FeatureTestBase
{
    use OpensTablesToAi;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTablesToAi();
        $this->initAllTest();
        AiVia::reset();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    /**
     * @param array<string, string> $headers
     */
    protected function request(string $path, array $headers = [], string $method = 'POST'): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return Request::create($path, $method, [], [], [], $server);
    }

    public function testHowARequestIsMarked(): void
    {
        $api = '/' . ltrim(trim(strval(admin_base_path()), '/') . '/api/data/information', '/');
        $webapi = '/' . ltrim(trim(strval(admin_base_path()), '/') . '/webapi/workflowTaskPage', '/');
        $screen = '/' . ltrim(trim(strval(admin_base_path()), '/') . '/data/information', '/');
        $token = ['Authorization' => 'Bearer an-api-key-or-a-token'];

        // a person on the screens
        $this->assertNull(AiVia::of($this->request($screen)));
        // the header is read only on a call of the API with an API key or an OAuth token
        $this->assertSame(AiVia::AI, AiVia::of($this->request($api, $token + ['X-Exment-Via' => 'AI'])));
        $this->assertSame(AiVia::MCP, AiVia::of($this->request($api, $token + ['X-Exment-Via' => 'mcp'])));
        $this->assertSame(AiVia::AI, AiVia::of($this->request($webapi, $token + ['X-Exment-Via' => 'ai'], 'GET')));
        $this->assertNull(AiVia::of($this->request($screen, ['X-Exment-Via' => 'ai'])));
        // the screens call webapi/* too (the poll of the badges), with the session and no token: not read
        $this->assertNull(AiVia::of($this->request($webapi, ['X-Exment-Via' => 'ai'], 'GET')));
        $this->assertNull(AiVia::of($this->request($api, ['X-Exment-Via' => 'ai'])));
        // a value that is not one of them
        $this->assertNull(AiVia::of($this->request($api, $token + ['X-Exment-Via' => 'robot'])));
        // marked by the code that acts for an AI assistant (also on the screens)
        $request = $this->request($screen);
        AiVia::mark($request);
        $this->assertSame(AiVia::AI, AiVia::of($request));
        AiVia::mark($request, 'something');
        $this->assertSame(AiVia::AI, AiVia::of($request));
    }

    public function testTheOperationLog(): void
    {
        $this->assertTrue(AiVia::tableHasColumn((new OperationLog())->getTable()));
        $path = trim(strval(admin_base_path()), '/') . '/api/data/information';
        $middleware = new LogOperation();
        // as on the site: the rows are written after the response (EXMENT_LOG_WRITE_MODE=after_response)
        $deferring = new \ReflectionProperty(LogWriter::class, 'deferring');
        LogWriter::begin();
        try {

        // marked while it runs (after the row was made): kept when the row is written
        $request = $this->request('/' . ltrim($path, '/'));
        $middleware->handle($request, function ($request) {
            AiVia::mark($request, AiVia::AI);
            return response('');
        });
        LogWriter::flush();
        $row = OperationLog::query()->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertSame(AiVia::AI, $row->via);

        // a person: empty
        $middleware->handle($this->request('/' . ltrim($path, '/')), fn () => response(''));
        LogWriter::flush();
        $this->assertNull(OperationLog::query()->orderByDesc('id')->first()?->via);
        } finally {
            $deferring->setValue(null, false);
        }
    }

    protected function lastRevision(\Exceedone\Exment\Model\CustomValue $value): ?Revision
    {
        return Revision::query()->where('revisionable_type', $value->getMorphClass())->where('revisionable_id', $value->id)->orderByDesc('id')->first();
    }

    public function testTheChangeHistory(): void
    {
        $table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
        $this->assertNotNull($table);
        $value = $table->getValueModel();
        $value->setValue(['text' => 'by a person']);
        $value->save();

        // a change made through the MCP server
        AiVia::mark(app('request'), AiVia::MCP);
        $value->setValue(['text' => 'by an AI']);
        $value->save();
        $revision = $this->lastRevision($value);
        $this->assertNotNull($revision);
        $this->assertSame(AiVia::MCP, $revision->via);

        // the mark on the comparison of the history
        $this->assertStringContainsString('exm-ai-via', AiVia::badge($revision->via));
        $this->assertStringContainsString(e(exmtrans('ai_via.mcp')), AiVia::badge($revision->via));

        // without a mark: empty
        app('request')->attributes->remove(AiVia::ATTRIBUTE);
        $value->setValue(['text' => 'by a person again']);
        $value->save();
        $last = $this->lastRevision($value);
        $this->assertNotSame($revision->id, $last?->id);
        $this->assertNull($last?->via);
        $this->assertSame('', AiVia::badge(null));
        $this->assertSame('', AiVia::badge('<script>'));
    }
}
