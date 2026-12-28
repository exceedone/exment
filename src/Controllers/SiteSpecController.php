<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\LogManagement\LogPrivacy;
use Exceedone\Exment\Services\LogManagement\LogSettings;
use Exceedone\Exment\Services\SiteSpec\ExcelWriter;
use Exceedone\Exment\Services\SiteSpec\MarkdownWriter;
use Exceedone\Exment\Services\SiteSpec\PdfWriter;
use Exceedone\Exment\Services\SiteSpec\SiteSpec;
use ExmentAdminCore\Admin\Auth\Database\OperationLog as OperationLogModel;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The design document of the site (SiteSpec, ISS02953): the system administrators choose what
 * and in which form (Markdown, Excel, PDF), and it is downloaded. Each download is kept in the
 * operation log. Off until it is turned on in Feature management.
 */
class SiteSpecController extends AdminControllerBase
{
    public const FORMATS = ['md', 'xlsx', 'pdf'];

    public function __construct()
    {
        $this->setPageInfo(exmtrans('site_spec.header'), exmtrans('site_spec.header'), exmtrans('site_spec.description'), 'fa-book');
    }

    public function index(Request $request, Content $content): Content
    {
        $this->allowed();
        $this->AdminContent($content);
        $content->row(view('exment::site_spec.index', [
            'tables' => SiteSpec::tables()->map(fn ($table) => ['name' => strval($table->table_name), 'label' => strval($table->table_view_name)])->all(),
            'sections' => SiteSpec::SECTIONS,
            'action' => admin_url('site_spec/download'),
        ]));
        return $content;
    }

    /**
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function download(Request $request)
    {
        $this->allowed();
        $format = in_array($request->input('format'), static::FORMATS, true) ? strval($request->input('format')) : 'md';
        $tables = $request->input('scope') === 'tables' ? array_values(array_filter(array_map('strval', (array) $request->input('tables', [])))) : null;
        $sections = array_values(array_intersect(SiteSpec::SECTIONS, array_map('strval', (array) $request->input('sections', SiteSpec::SECTIONS))));
        if (count($sections) === 0) {
            $sections = SiteSpec::SECTIONS;
        }
        $spec = SiteSpec::build($tables, $sections);
        $this->logDownload($request, $format, $tables, $sections);

        $name = 'exment-design-' . now()->format('Ymd-His');
        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'exment-spec');
            ExcelWriter::write($spec, strval($path));
            // not kept by a browser or a proxy (as the export of the access review)
            return response()->download(strval($path), "$name.xlsx", ['Cache-Control' => 'no-store'])->deleteFileAfterSend(true);
        }
        if ($format === 'pdf') {
            return response(PdfWriter::write($spec), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $name . '.pdf"',
                'Cache-Control' => 'no-store',
            ]);
        }
        return response(MarkdownWriter::write($spec), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '.md"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** The feature on (else not found). The endpoint is for the system administrators (Auth\Permission). */
    protected function allowed(): void
    {
        if (!Features::allowed(Features::SITE_SPEC)) {
            abort(404);
        }
    }

    /**
     * Keep the download in the operation log (also when the log keeps only the changes).
     *
     * @param string[]|null $tables
     * @param string[] $sections
     */
    protected function logDownload(Request $request, string $format, ?array $tables, array $sections): void
    {
        if (LogSettings::logsMethod('POST')) {
            // the middleware keeps it
            return;
        }
        $user = \Exment::user();
        try {
            OperationLogModel::create([
                'user_id' => isset($user) ? $user->id : 0,
                'path' => substr($request->path(), 0, 255),
                'method' => $request->method(),
                'ip' => LogPrivacy::ip($request->getClientIp()),
                'input' => json_encode(['format' => $format, 'tables' => $tables, 'sections' => $sections]),
            ]);
        } catch (\Exception $e) {
            // a record that cannot be written does not stop the download
        }
    }
}
