<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\DocumentDelivery;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Document\DocumentDeliveries;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page of a document sent by mail (ISS02990, S5), for people who do not sign in:
 * /{receive}/{token} the document (A4) and its download, /{receive}/{token}/pdf the PDF shown in
 * the page, /{receive}/{token}/download the PDF to keep. Each opening and download is written down.
 * A key not known, ended or revoked is "not here" (404), with nothing of the document.
 */
class DocumentReceiveController extends \App\Http\Controllers\Controller
{
    public function show(Request $request, string $token): Response
    {
        $delivery = DocumentDeliveries::resolve($token);
        if (!isset($delivery)) {
            return $this->gone();
        }
        // the opening is written when the page tells it (opened), not on this fetch: a scanner of
        // mails that fetches the link ahead does not open it
        $summary = (array)($delivery->summary ?? []);
        $html = view('exment::document_delivery.receive', [
            'gone' => false,
            'site_name' => System::site_name(),
            'title' => strval($summary['title'] ?? ''),
            'issuer' => strval($summary['issuer'] ?? ''),
            'addressee' => strval($summary['addressee'] ?? ''),
            'rows' => DocumentDeliveries::summaryRows($delivery),
            'pdf_url' => DocumentDeliveries::url($token) . '/pdf',
            'download_url' => DocumentDeliveries::url($token) . '/download',
            'opened_url' => DocumentDeliveries::url($token) . '/opened',
            'expires_at' => $delivery->expires_at,
        ])->render();
        return response($html)->withHeaders($this->pageHeaders());
    }

    /**
     * The page tells that it was shown in a browser: the opening is written (once a page load).
     */
    public function opened(Request $request, string $token): Response
    {
        $delivery = DocumentDeliveries::resolve($token);
        if (!isset($delivery)) {
            return response('', 404)->withHeaders($this->pageHeaders());
        }
        DocumentDeliveries::record($delivery, 'open');
        return response('', 204)->withHeaders($this->pageHeaders());
    }

    public function pdf(Request $request, string $token): Response
    {
        return $this->file($token, 'inline');
    }

    public function download(Request $request, string $token): Response
    {
        return $this->file($token, 'attachment');
    }

    protected function file(string $token, string $disposition): Response
    {
        $delivery = DocumentDeliveries::resolve($token);
        $content = isset($delivery) ? DocumentDeliveries::issuedPdf($delivery) : null;
        if (!isset($delivery, $content)) {
            return $this->gone();
        }
        if ($disposition === 'attachment') {
            DocumentDeliveries::record($delivery, 'download');
        }
        $name = strval(optional($delivery->issue())->file_name ?: 'document.pdf');
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition . "; filename=\"document.pdf\"; filename*=UTF-8''" . rawurlencode($name),
            'X-Content-Type-Options' => 'nosniff',
        ] + $this->pageHeaders());
    }

    protected function gone(): Response
    {
        $html = view('exment::document_delivery.receive', [
            'gone' => true,
            'site_name' => System::site_name(),
        ])->render();
        return response($html, 404)->withHeaders($this->pageHeaders());
    }

    /**
     * @return array<string, string>
     */
    protected function pageHeaders(): array
    {
        return [
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cache-Control' => 'no-store',
        ];
    }
}
