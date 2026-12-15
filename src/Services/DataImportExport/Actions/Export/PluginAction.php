<?php

namespace Exceedone\Exment\Services\DataImportExport\Actions\Export;

use Exceedone\Exment\Services\DataImportExport\Providers\Export;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Enums\PluginType;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Mime\MimeTypes;

/**
 * Export using Plugin
 */
class PluginAction extends CustomTableAction
{
    // @phpstan-ignore-next-line
    protected $custom_view;

    // @phpstan-ignore-next-line
    protected $plugin;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->custom_table = array_get($args, 'custom_table');

        $this->custom_view = array_get($args, 'custom_view');

        $this->grid = array_get($args, 'grid');
    }

    // @phpstan-ignore-next-line
    public function plugin($plugin)
    {
        $this->plugin = Plugin::getPluginByUUID($plugin);

        return $this;
    }

    // @phpstan-ignore-next-line
    public function datalist()
    {
        $providers = [];

        // get default data
        // todo プラグインエクスポートで通常ビューのプロバイダーを使うための修正です
        $providers[] = new Export\ViewProvider([
            'custom_table' => $this->custom_table,
            'custom_view' => $this->custom_view,
            'grid' => $this->grid
        ]);

        $datalist = [];
        foreach ($providers as $provider) {
            if (!$provider->isOutput()) {
                continue;
            }

            $datalist[] = ['name' => $provider->name(), 'outputs' => $provider->data()];
            $this->count .= $provider->getCount();
        }

        return $datalist;
    }

    /**
     * Execute output
     *
     * @return void
     */
    public function execute()
    {
        $this->plugin(request()->get('plugin_uuid'));

        $pluginClass = $this->plugin->getClass(PluginType::EXPORT, ['custom_table' => $this->custom_table]);

        $pluginClass->defaultProvider(new Export\DefaultTableProvider([
            'custom_table' => $this->custom_table,
            'grid' => $this->grid
        ]));

        // todo プラグインエクスポートで通常ビューのプロバイダーを使うための修正です
        $pluginClass->viewProvider(new Export\ViewProvider([
            'custom_table' => $this->custom_table,
            'custom_view' => $this->custom_view,
            'grid' => $this->grid
        ]));

        $file = null;
        try {
            $file = $pluginClass->execute();

            $response = $this->downloadResponse($file, $pluginClass->getFileName());

            $response->send();
            exit;
        }
        // Delete if exception
        finally {
            if (isset($file) && is_string($file) && \File::exists($file)) {
                \File::delete($file);
            }
        }
    }

    /**
     * The download of the file a plugin made, with its content type.
     *
     * The type comes from the extension of the download name. A name without a known extension
     * is typed from the content of the file, and "application/octet-stream" is what is left.
     * Without it no Content-Type is sent and PHP's default (text/html) goes out with the file.
     *
     * @param string|\SplFileInfo $file
     * @param string|null $fileName
     * @return BinaryFileResponse
     */
    public function downloadResponse($file, $fileName): BinaryFileResponse
    {
        $response = response()->download($file, $fileName);

        $extension = strtolower(pathinfo(strval($fileName), PATHINFO_EXTENSION));
        $type = $extension === '' ? null : (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null);
        if ($type === null) {
            try {
                $type = $response->getFile()->getMimeType();
            } catch (\LogicException $e) {
                // no guesser on this server (no fileinfo extension)
                $type = null;
            }
        }
        $response->headers->set('Content-Type', $type ?: 'application/octet-stream');

        // if string(tmp file), set deleteFileAfterSend
        if (is_string($file)) {
            $response->deleteFileAfterSend(true);
        }

        return $response->prepare(request());
    }
}
