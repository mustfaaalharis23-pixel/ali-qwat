<?php

namespace Tests\Feature;

use App\Invoices\InvoiceDocument;
use App\Invoices\PurchaseLabelDocument;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Tests\TestCase;

/**
 * The PDFs are drawn by Chrome, which a Node script starts. On a shared hosting server the default node is too old for
 * puppeteer and Chrome cannot use its sandbox, so two settings point to a newer node and start Chrome without the sandbox.
 *
 * A fake node stands in for the real one: it writes down what it was asked to run and fails, so no browser starts.
 */
class PdfBrowserSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $fakeNode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/waqt-fake-node-'.uniqid();
        File::ensureDirectoryExists($this->directory);

        $this->fakeNode = "{$this->directory}/node";
        File::put($this->fakeNode, "#!/bin/sh\nprintf '%s' \"\$2\" > \"{$this->directory}/command.json\"\nexit 1\n");
        chmod($this->fakeNode, 0755);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    /**
     * EN: When NODE_BINARY is set, the purchase label PDF is drawn by that node, not the server's default one.
     * AR: إذا NODE_BINARY مضبوط، ملصق فاتورة الشراء ينرسم بهذا الـ node، مو بالـ node الافتراضي مال السيرفر.
     */
    public function test_the_label_pdf_runs_the_node_binary_from_the_settings(): void
    {
        config()->set('services.node.path', $this->fakeNode);

        $this->drawLabel();

        $this->assertFileExists("{$this->directory}/command.json");
    }

    /**
     * EN: When CHROME_NO_SANDBOX is on, the label PDF starts Chrome with --no-sandbox.
     * AR: إذا CHROME_NO_SANDBOX مفعّل، ملصق فاتورة الشراء يشغّل Chrome بـ --no-sandbox.
     */
    public function test_the_label_pdf_starts_chrome_without_its_sandbox_when_the_setting_is_on(): void
    {
        config()->set('services.node.path', $this->fakeNode);
        config()->set('services.chrome.no_sandbox', true);

        $this->drawLabel();

        $this->assertContains('--no-sandbox', $this->chromeArguments());
    }

    /**
     * EN: When CHROME_NO_SANDBOX is off, Chrome keeps its sandbox, as it does on a developer's computer.
     * AR: إذا CHROME_NO_SANDBOX مطفي، Chrome يبقى بالـ sandbox مالته، مثل ما يشتغل على جهاز المطوّر.
     */
    public function test_chrome_keeps_its_sandbox_when_the_setting_is_off(): void
    {
        config()->set('services.node.path', $this->fakeNode);
        config()->set('services.chrome.no_sandbox', false);

        $this->drawLabel();

        $this->assertNotContains('--no-sandbox', $this->chromeArguments());
    }

    /**
     * EN: The order invoice PDF follows the same two settings: it runs the node from NODE_BINARY and starts Chrome
     *     with --no-sandbox when CHROME_NO_SANDBOX is on.
     * AR: فاتورة الطلب PDF تمشي على نفس الإعدادين: تشغّل الـ node مال NODE_BINARY وتشغّل Chrome بـ --no-sandbox
     *     إذا CHROME_NO_SANDBOX مفعّل.
     */
    public function test_the_order_invoice_pdf_follows_the_same_settings(): void
    {
        config()->set('services.node.path', $this->fakeNode);
        config()->set('services.chrome.no_sandbox', true);

        try {
            app(InvoiceDocument::class)->pdf(Order::factory()->create());
        } catch (ProcessFailedException) {
            // The fake node fails on purpose once it has written down the command.
        }

        $this->assertFileExists("{$this->directory}/command.json");
        $this->assertContains('--no-sandbox', $this->chromeArguments());
    }

    private function drawLabel(): void
    {
        try {
            app(PurchaseLabelDocument::class)->pdf(Invoice::factory()->purchase()->create()->fresh());
        } catch (ProcessFailedException) {
            // The fake node fails on purpose once it has written down the command.
        }
    }

    /**
     * @return list<string> the arguments Chrome was asked to start with
     */
    private function chromeArguments(): array
    {
        $this->assertFileExists("{$this->directory}/command.json");

        $command = json_decode(File::get("{$this->directory}/command.json"), true, flags: JSON_THROW_ON_ERROR);

        return $command['options']['args'];
    }
}
