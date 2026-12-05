<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DesignDocument;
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
        ]));
        return $content;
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
