<?php

namespace App\Invoices;

use Spatie\Browsershot\Browsershot;

/**
 * The browser that draws the PDFs, set up from the server's settings in one place for every document.
 *
 * On a shared hosting server the default node can be too old for puppeteer, so NODE_BINARY points to a newer one, and
 * Chrome cannot use its sandbox there, so CHROME_NO_SANDBOX starts it without. Chrome only opens the pages this system
 * draws itself, never an outside site. On a developer's computer the settings stay empty and nothing changes.
 */
class PdfBrowser
{
    /**
     * A page of this HTML, with its backgrounds printed, ready to be sized and saved as a PDF.
     */
    public static function page(string $html): Browsershot
    {
        $browsershot = Browsershot::html($html)
            ->showBackground()
            ->timeout(60);

        if (is_string($node = config('services.node.path')) && $node !== '') {
            $browsershot->setNodeBinary($node);
        }

        if (is_string($chrome = config('services.chrome.path')) && $chrome !== '') {
            $browsershot->setChromePath($chrome);
        }

        if (config('services.chrome.no_sandbox') === true) {
            $browsershot->noSandbox();
        }

        return $browsershot;
    }
}
