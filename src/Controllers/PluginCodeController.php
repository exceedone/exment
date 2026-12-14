<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Auth\Permission as Checker;
use ExmentAdminCore\Admin\Layout\Row;
use ExmentAdminCore\Admin\Widgets\Box;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Enums\Permission;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Validator;

class PluginCodeController extends AdminControllerBase
{
    use CodeTreeTrait;

    // @phpstan-ignore-next-line
    protected $plugin;

    protected const node_key = Define::SYSTEM_KEY_SESSION_FILE_NODELIST;

    /**
     * constructer
     *
     */
    public function __construct()
    {
        $this->setPageInfo(exmtrans("plugincode.header"), exmtrans("plugincode.header"), exmtrans("plugincode.description"), 'fa-plug');
    }

    /**
     * Showing code edit page
     *
     * @param Request $request
     * @param Content $content
     * @param $id
     * @return Content|false
     */
    public function edit(Request $request, Content $content, $id)
    {
        $this->AdminContent($content);
        session()->forget(static::node_key);

        if (!static::canEditCode()) {
            Checker::error();
            return false;
        }
        $this->plugin = static::findPluginOrAbort($id);
        $content->row(function (Row $row) use ($request, $id) {
            // get nodeid
            $json = $this->getTreeDataJson($request);
            $node = collect($json)->first(function ($j) {
                return isMatchString(array_get($j, 'path'), '/');
            });

            $row->column(9, view('exment::plugin.editor.upload', [
                'url' => admin_url("plugin/edit_code/$id/fileupload"),
                'filepath' => '/',
                'message' => exmtrans('plugincode.message.upload_file'),
                'nodeid' => array_get($node, 'id'),
            ]));

            $row->column(3, $this->getJsTreeBox($id));
        });

        return $content;
    }

    // @phpstan-ignore-next-line
    protected function getJsTreeBox($id)
    {
        $view = view('exment::widgets.jstree', [
            'data_get_url' => "$id/getTree",
            'file_get_url' => "$id/selectFile",
        ]);
        $box = new Box('', $view);
        $box->tools(view('exment::plugin.editor.buttons', [
            'id' => $id,
        ]))->style('info');

        return $box->render();
    }

    /**
     * Get file tree data
     *
     * @param Request $request
     * @param $id
     * @return false|\Illuminate\Http\JsonResponse
     */
    // @phpstan-ignore-next-line
    public function getTreeData(Request $request, $id)
    {
        if (!static::canEditCode()) {
            Checker::error();
            return false;
        }
        $this->plugin = static::findPluginOrAbort($id);

        return response()->json($this->getTreeDataJson($request));
    }

    /**
     * Get file tree data
     *
     * @param Request $request
     * @return array|\Illuminate\Contracts\Foundation\Application|\Illuminate\Session\SessionManager|\Illuminate\Session\Store|mixed
     */
    protected function getTreeDataJson(Request $request)
    {
        if (session()->has(static::node_key)) {
            return session(static::node_key);
        }

        $json = [];
        $this->setDirectoryNodes('/', '#', $json, true);

        // set session
        session([static::node_key => $json]);
        return $json;
    }

    /**
     * Upload file to target folder
     *
     * @param Request $request
     * @param $id
     * @return false|\Illuminate\Http\RedirectResponse
     * @throws FileNotFoundException
     */
    // @phpstan-ignore-next-line
    public function fileupload(Request $request, $id)
    {
        // Editing plugin code executes arbitrary PHP; disabled in shared/multi-tenant.
        if (!config('exment.plugin_upload_enabled', true)) {
            abort(403);
        }
        if (!static::canEditCode()) {
            Checker::error();
            return false;
        }
        $this->plugin = static::findPluginOrAbort($id);

        $validator = \Validator::make($request->all(), [
            'nodeid' => 'required',
        ]);
        if ($validator->fails()) {
            return back()->with('errorMess', exmtrans("plugincode.error.folder_notfound"));
        }

        if ($request->hasfile('fileUpload')) {
            $nodeid = $request->get('nodeid');
            $folder_path = $this->getNodePath($nodeid);
            if (is_null($folder_path)) {
                return back()->with('errorMess', exmtrans("plugincode.error.node_notfound"));
            }

            $upload_files = $request->file('fileUpload');

            foreach ($upload_files as $upload_file) {
                $filename = $upload_file->getClientOriginalName();

                $this->plugin->putAsPluginFile($folder_path, $filename, $upload_file);
            }

            $this->updatePluginDatetime();
            admin_toastr(exmtrans('common.message.success_execute'));
            return back();
        }
        // if not exists, return back and message
        return back()->with('errorMess', exmtrans("plugin.help.errorMess"));
    }

    /**
     * Get child form html for selected file
     *
     * @param Request $request
     * @param $id
     * @return array
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    public function getFileEditForm(Request $request, $id)
    {
        $this->plugin = static::findPluginOrAbort($id);

        list($view, $isBox) = $this->getFileEditFormView($request, $id);

        if ($isBox) {
            $box = new Box('', $view);
            $view = $box->style('info');
        }
        return [
            'editor' => $view->render()
        ];
    }

    /**
     * Get child form html for selected file
     *
     * @param Request $request
     * @param $id
     * @return array|void
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    protected function getFileEditFormView(Request $request, $id)
    {
        $validator = \Validator::make($request->all(), [
            'nodeid' => 'required',
        ]);
        if ($validator->fails()) {
            return [view('exment::plugin.editor.info'), false];
        }

        $nodeid = $request->get('nodeid');
        $nodepath = $this->getNodePath($nodeid);
        if (is_null($nodepath)) {
            return [view('exment::plugin.editor.info', [
                'message' => exmtrans('plugincode.error.node_notfound'),
            ]), false];
        }

        try {
            if ($this->plugin->isPathDir($nodepath)) {
                return [view('exment::plugin.editor.upload', [
                    'url' => admin_url("plugin/edit_code/$id/fileupload"),
                    'filepath' => $nodepath,
                    'message' => exmtrans('plugincode.message.upload_file'),
                    'nodeid' => $nodeid,
                ]), false];
            }

            list($mode, $image, $can_delete) = $this->getPluginFileType($nodepath);

            $message = exmtrans('plugincode.message.irregular_ext');

            if (isset($image)) {
                $filedata = $this->plugin->getPluginFiledata($nodepath);
                return [view('exment::plugin.editor.image', [
                    'image' => base64_encode($filedata),
                    'url' => admin_url("plugin/edit_code/$id"),
                    'ext' => $image,
                    'filepath' => $nodepath,
                    'nodeid' => $nodeid,
                    'can_delete' => $can_delete,
                ]), true];
            } elseif ($mode !== false) {
                $filedata = $this->plugin->getPluginFiledata($nodepath);
                $enc = mb_detect_encoding($filedata, ['UTF-8', 'UTF-16', 'ASCII', 'ISO-2022-JP', 'EUC-JP', 'SJIS'], true);
                if ($enc == 'UTF-8') {
                    return [view('exment::plugin.editor.code', [
                        'url' => admin_url("plugin/edit_code/$id"),
                        'filepath' => $nodepath,
                        'nodeid' => $nodeid,
                        'filedata' => $filedata,
                        'mode' => $mode,
                    ]), true];
                } else {
                    $message = exmtrans('plugincode.message.irregular_enc');
                }
            }

            return [view('exment::plugin.editor.other', [
                'url' => admin_url("plugin/edit_code/$id"),
                'filepath' => $nodepath,
                'nodeid' => $nodeid,
                'can_delete' => $can_delete,
                'message' => $message
            ]), false];
        } catch (FileNotFoundException $ex) {
            return [view('exment::plugin.editor.info'), false];
        }
    }

    /**
     * Get CodeMirror mode and image type of file
     *
     * @param string $nodepath
     * @return array [CodeMirror mode, image extension, deletable flg]
     */
    // @phpstan-ignore-next-line
    protected function getPluginFileType($nodepath)
    {
        // exclude config.json
        if (mb_strtolower(basename($nodepath)) === 'config.json') {
            return [false, null, false];
        }

        // check extension
        $ext = \File::extension($nodepath);
        $mode = false;
        $image = null;

        switch ($ext) {
            case 'php':
            case 'css':
                $mode = $ext;
                break;
            case 'js':
                $mode = 'javascript';
                break;
            case 'json':
                $mode = "{ name: 'javascript', json: true}";
                break;
            case 'txt':
                $mode = null;
                break;
            case 'jpg':
            case 'jpeg':
                $image = 'jpeg';
                break;
            case 'gif':
                $image = 'gif';
                break;
            case 'png':
                $image = 'png';
                break;
        }
        return [$mode, $image, true];
    }

    /**
     * delete target file from plugin folder
     *
     * @param Request $request
     * @param $id
     * @return false|Response
     * @throws FileNotFoundException
     */
    // @phpstan-ignore-next-line
    public function delete(Request $request, $id)
    {
        // Editing plugin code executes arbitrary PHP; disabled in shared/multi-tenant.
        if (!config('exment.plugin_upload_enabled', true)) {
            abort(403);
        }
        if (!static::canEditCode()) {
            Checker::error();
            return false;
        }
        $this->plugin = static::findPluginOrAbort($id);

        $validator = Validator::make($request->all(), [
            'nodeid' => 'required',
        ]);

        if ($validator->fails()) {
            return getAjaxResponse([
                'result'  => false,
                'toastr' => $validator->errors()->first(),
                'reload' => false,
            ]);
        }

        $nodeid = $request->get('nodeid');
        $nodepath = $this->getNodePath($nodeid);
        if (is_null($nodepath)) {
            return getAjaxResponse([
                'result'  => false,
                'toastr' => exmtrans('plugincode.error.node_notfound'),
                'reload' => false,
            ]);
        }

        $this->plugin->deletePluginFile($nodepath);

        $this->updatePluginDatetime();

        return getAjaxResponse([
            'result'  => true,
            'toastr' => trans('admin.delete_succeeded'),
            'reload' => false,
        ]);
    }

    /**
     * update file in plugin folder
     *
     * @param Request $request
     * @param $id
     * @return false|Response
     * @throws FileNotFoundException
     */
    // @phpstan-ignore-next-line
    public function store(Request $request, $id)
    {
        // Editing plugin code executes arbitrary PHP; disabled in shared/multi-tenant.
        if (!config('exment.plugin_upload_enabled', true)) {
            abort(403);
        }
        if (!static::canEditCode()) {
            Checker::error();
            return false;
        }
        $this->plugin = static::findPluginOrAbort($id);

        $validator = Validator::make($request->all(), [
            'nodeid' => 'required',
            'edit_file' => 'required',
        ]);

        if ($validator->fails()) {
            return getAjaxResponse([
                'result'  => false,
                'toastr' => $validator->errors()->first(),
                'reload' => false,
            ]);
        }

        $nodeid = $request->get('nodeid');
        $nodepath = $this->getNodePath($nodeid);
        if (is_null($nodepath)) {
            return getAjaxResponse([
                'result'  => false,
                'toastr' => exmtrans('plugincode.error.node_notfound'),
                'reload' => false,
            ]);
        }
        $edit_file = $request->get('edit_file');

        $this->plugin->putPluginFile($nodepath, $edit_file);

        $this->updatePluginDatetime();

        return getAjaxResponse([
            'result'  => true,
            'toastr' => trans('admin.save_succeeded'),
            'reload' => false,
        ]);
    }


    /**
     * Update plugin's updated_at. Because sync files from crowd.
     *
     * @return void
     */
    protected function updatePluginDatetime()
    {
        $this->plugin->update([
            'updated_at' => \Carbon\Carbon::now(),
        ]);
    }


    // @phpstan-ignore-next-line
    protected function getDirectoryPaths($folder)
    {
        return $this->plugin->getPluginDirPaths($folder, false);
    }


    // @phpstan-ignore-next-line
    protected function getFilePaths($folder)
    {
        return $this->plugin->getPluginFilePaths($folder, false);
    }

    /**
     * The plugin of the id in the url. An id of no plugin (deleted, or typed by hand)
     * answers 404 instead of failing later on null.
     *
     * @param mixed $id
     * @return Plugin
     */
    protected static function findPluginOrAbort($id): Plugin
    {
        $plugin = Plugin::getEloquent($id);
        if (!$plugin instanceof Plugin) {
            abort(404);
        }
        return $plugin;
    }

    /**
     * The code editor reads and writes the PHP of a plugin, which the server
     * runs: it needs the permission of all plugins (as uploading a plugin),
     * not the setting permission of one plugin. Not in the demo mode.
     */
    protected static function canEditCode(): bool
    {
        return \Exment::user()->hasPermission(Permission::PLUGIN_ALL) && !\Exceedone\Exment\Services\DemoMode::enabled();
    }
}
