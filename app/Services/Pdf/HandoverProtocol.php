<?php

namespace App\Services\Pdf;

use App\ApplicationSettings;
use App\Models\DeviceHandover;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Print-ready handover protocol for signing (device issue or return). */
class HandoverProtocol
{
    public function __construct(private BrandLogo $logo, private ApplicationSettings $settings) {}

    public function render(DeviceHandover $handover): string
    {
        $dompdf = new Dompdf($this->options());
        $dompdf->loadHtml($this->html($handover), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $gray = [0.45, 0.45, 0.45];
        $height = $canvas->get_height();
        $canvas->page_text(50, $height - 38, __(':number · After signing, scan and upload to the protocol in the system.', ['number' => $handover->number]), $font, 7.5, $gray);
        $canvas->page_text($canvas->get_width() - 100, $height - 38, __('Page {PAGE_NUM} of {PAGE_COUNT}'), $font, 7.5, $gray);

        return (string) $dompdf->output();
    }

    public function html(DeviceHandover $handover): string
    {
        $handover->loadMissing(['assets', 'user', 'createdBy']);
        $values = $this->settings->values();
        $accent = $this->settings->accentHex();

        return view('pdf.handover', [
            'handover' => $handover,
            'organization' => (string) ($values['organization_name'] ?: $values['app_name']),
            'logo' => $this->logo->dataUri(),
            'appName' => $values['show_app_name_documents'] ? $this->settings->name() : null,
            'accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent) === 1 ? $accent : ApplicationSettings::DEFAULT_ACCENT,
            'extraText' => trim((string) $values['handover_extra_text']),
        ])->render();
    }

    public function filename(DeviceHandover $handover): string
    {
        return 'uebergabeprotokoll-'.str_pad((string) $handover->getKey(), 6, '0', STR_PAD_LEFT).'.pdf';
    }

    private function options(): Options
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('chroot', [base_path('public'), storage_path('app')]);
        $options->set('tempDir', storage_path('framework/cache'));
        $options->set('fontCache', storage_path('framework/cache'));

        return $options;
    }
}
