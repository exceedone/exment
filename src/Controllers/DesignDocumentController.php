<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DesignDocument;
use Exceedone\Exment\Services\DesignDocumentHistory;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The design document of the site (ISS02953): the system administrators choose the tables and the
 * parts and download it as Markdown, while the feature is on. The download is a POST, so the
 * operation log keeps it too; DesignDocument::log() writes what was chosen.
 */
class DesignDocumentController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('design_document.title'), exmtrans('design_document.title'), exmtrans('design_document.description'), 'fa-file-text-o');
    }

    protected static function guard(): LoginUser
    {
        $user = \Exment::user();
        if (!($user instanceof LoginUser) || !$user->hasPermission(Permission::SYSTEM) || !DesignDocument::enabled()) {
            abort(403);
        }
        return $user;
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $content->row(view('exment::design_document.index', [
            'tables' => DesignDocument::tables(),
            'sections' => DesignDocument::SECTIONS,
            'action' => admin_url('design_document/download'),
            'kept' => DesignDocumentHistory::list(),
            'compareAction' => admin_url('design_document/compare'),
        ]));
        return $content;
    }

    /**
     * Keep the contents of the site now (ISS02953, PR 3); a failure does not stop the download.
     */
    protected static function keep(string $by): void
    {
        try {
            DesignDocumentHistory::keep($by);
        } catch (\Throwable $e) {
            \Log::warning('design document: could not be kept', ['exception' => $e]);
        }
    }

    /**
     * What changed between a design document kept and now (or another one kept), as Markdown or Excel.
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function compare(Request $request)
    {
        $user = static::guard();
        $request->validate([
            'before' => 'required|string|max:64',
            'after' => 'nullable|string|max:64',
            'format' => 'nullable|in:md,xlsx',
        ]);
        $beforeName = strval($request->get('before'));
        $afterName = strval($request->get('after') ?: 'now');
        $before = DesignDocumentHistory::load($beforeName);
        $after = $afterName === 'now' ? DesignDocumentHistory::snapshot(strval($user->user_name ?? '')) : DesignDocumentHistory::load($afterName);
        if ($before === null || $after === null) {
            return back()->withErrors(['before' => exmtrans('design_document.compare_not_found')]);
        }
        $format = $request->get('format') === 'xlsx' ? 'xlsx' : 'md';
        DesignDocument::log(null, ['compare: ' . $beforeName . ' .. ' . $afterName], intval($user->base_user_id), $format);
        $name = 'design-document-changes-' . now()->format('Ymd-His');
        if ($format === 'xlsx') {
            return response()->download(DesignDocumentHistory::diffXlsx($before, $after), $name . '.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Content-Type-Options' => 'nosniff',
            ])->deleteFileAfterSend(true);
        }
        return response(DesignDocumentHistory::diffMarkdown($before, $after), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '.md"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function download(Request $request)
    {
        $user = static::guard();
        $request->validate([
            'scope' => 'nullable|in:all,tables',
            'format' => 'nullable|in:md,xlsx',
            'tables' => 'nullable|array',
            'tables.*' => 'string|max:255',
            'sections' => 'nullable|array',
            'sections.*' => 'in:' . implode(',', DesignDocument::SECTIONS),
        ]);
        $tables = $request->get('scope') === 'tables' ? array_values(array_map('strval', (array)$request->get('tables', []))) : null;
        if ($tables === []) {
            return back()->withErrors(['tables' => exmtrans('design_document.choose_tables')])->withInput();
        }
        $sections = $request->has('sections') ? array_values(array_map('strval', (array)$request->get('sections'))) : null;
        // the tables first, whatever is chosen
        if ($sections !== null && !in_array('tables', $sections, true)) {
            array_unshift($sections, 'tables');
        }
        $by = strval($user->user_name ?? '');
        $name = 'design-document-' . now()->format('Ymd-His');
        // kept each time it is made, to compare with later (ISS02953, PR 3)
        static::keep($by);
        // Excel (ISS02953, PR 2): the same contents, a sheet per part and per table
        if ($request->get('format') === 'xlsx') {
            $path = \Exceedone\Exment\Services\DesignDocumentSheets::xlsx($tables, $sections, $by);
            DesignDocument::log($tables, $sections, intval($user->base_user_id), 'xlsx');
            return response()->download($path, $name . '.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Content-Type-Options' => 'nosniff',
            ])->deleteFileAfterSend(true);
        }
        $markdown = DesignDocument::markdown($tables, $sections, $by);
        DesignDocument::log($tables, $sections, intval($user->base_user_id));
        $name .= '.md';
        return response($markdown, 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
