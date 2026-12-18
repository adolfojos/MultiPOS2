<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Export;

use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Sales\Contract\TicketRendererInterface;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Sales\ValueObject\RenderedTicket;
use MultiPOS\Domain\Sales\ValueObject\TicketFormat;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

final readonly class ThermalTicketRenderer implements TicketRendererInterface
{
    public function render(
        Tenant $tenant,
        Sale $sale,
        ?Customer $customer,
        TicketFormat $format,
    ): RenderedTicket {
        $safeInvoice = preg_replace('/[^A-Za-z0-9_-]/', '_', $sale->invoiceNumber()) ?? 'ticket';

        return match ($format) {
            TicketFormat::PLAIN_TEXT => new RenderedTicket(
                content: $this->renderPlainText($tenant, $sale, $customer),
                contentType: 'text/plain; charset=utf-8',
                filename: sprintf('ticket_%s.txt', $safeInvoice),
            ),
            TicketFormat::HTML => new RenderedTicket(
                content: $this->renderHtml($tenant, $sale, $customer),
                contentType: 'text/html; charset=utf-8',
                filename: sprintf('ticket_%s.html', $safeInvoice),
            ),
        };
    }

    private function renderPlainText(Tenant $tenant, Sale $sale, ?Customer $customer): string
    {
        $config = $tenant->ticketConfig();
        $fiscal = $tenant->fiscalData();
        $width = $config->paperWidthMm === 58 ? 32 : 48;
        $sep = str_repeat('-', $width);

        $lines = [];
        $lines[] = $this->center($tenant->businessName(), $width);

        if ($config->showRif) {
            $lines[] = $this->center($fiscal->legalName, $width);
            $lines[] = $this->center('RIF: ' . $fiscal->rif->value, $width);
        }

        $lines[] = $this->center($fiscal->fiscalAddress, $width);
        $lines[] = $this->center('Tel: ' . $fiscal->phone->e164, $width);

        if ($config->headerText !== '') {
            $lines[] = $this->center($config->headerText, $width);
        }

        $lines[] = $sep;

        if ($sale->isVoided()) {
            $lines[] = $this->center('*** COMPROBANTE ANULADO ***', $width);
            $lines[] = $sep;
        }

        $lines[] = $this->pair('Comprobante:', $sale->invoiceNumber(), $width);
        $lines[] = $this->pair('Fecha:', $sale->createdAt()->format('d/m/Y H:i'), $width);

        if ($config->showExchangeRate) {
            $lines[] = $this->pair('Tasa BCV/Ref:', 'Bs. ' . $sale->appliedRate()->toDecimalString(), $width);
        }

        if ($customer !== null) {
            $lines[] = $this->pair('Cliente:', $customer->fullName(), $width);
            $lines[] = $this->pair('Doc:', $customer->documentId(), $width);
        }

        $lines[] = $sep;

        foreach ($sale->items() as $item) {
            $lines[] = mb_substr($item->productNameSnapshot, 0, $width);
            $qtyLine = sprintf('%d x USD %s', $item->quantity, $item->unitPriceUsd->toDecimalString());
            $lines[] = $this->pair($qtyLine, 'USD ' . $item->lineTotalUsd()->toDecimalString(), $width);
            $lines[] = $this->pair('  Bs.', 'Bs. ' . $item->lineTotalVes()->toDecimalString(), $width);
        }

        $lines[] = $sep;
        $lines[] = $this->pair('TOTAL USD:', 'USD ' . $sale->totalUsd()->toDecimalString(), $width);
        $lines[] = $this->pair('TOTAL VES:', 'Bs. ' . $sale->totalVes()->toDecimalString(), $width);

        if ($sale->changeUsd()->isPositive()) {
            $lines[] = $this->pair('VUELTO USD:', 'USD ' . $sale->changeUsd()->toDecimalString(), $width);
        }

        $lines[] = $sep;
        $lines[] = 'PAGOS RECIBIDOS:';

        foreach ($sale->payments() as $payment) {
            $label = $payment->method->label();

            if ($payment->reference !== null) {
                $label .= ' #' . $payment->reference;
            }

            $lines[] = $this->pair($label, $payment->amount->formatWithSymbol(), $width);
        }

        if ($sale->isVoided() && $sale->voidReason() !== null) {
            $lines[] = $sep;
            $lines[] = 'Motivo anulacion: ' . $sale->voidReason();
        }

        $lines[] = $sep;

        if ($config->footerText !== '') {
            $lines[] = $this->center($config->footerText, $width);
        }

        return implode("\n", $lines) . "\n";
    }

    private function renderHtml(Tenant $tenant, Sale $sale, ?Customer $customer): string
    {
        $config = $tenant->ticketConfig();
        $fiscal = $tenant->fiscalData();
        $paperMm = $config->paperWidthMm;

        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $itemsRows = '';

        foreach ($sale->items() as $item) {
            $itemsRows .= sprintf(
                '<tr><td><strong>%s</strong><br><small>%d x USD %s</small></td><td class="num">USD %s<br><small>Bs. %s</small></td></tr>',
                $e($item->productNameSnapshot),
                $item->quantity,
                $e($item->unitPriceUsd->toDecimalString()),
                $e($item->lineTotalUsd()->toDecimalString()),
                $e($item->lineTotalVes()->toDecimalString()),
            );
        }

        $paymentsRows = '';

        foreach ($sale->payments() as $payment) {
            $ref = $payment->reference !== null ? ' (' . $e($payment->reference) . ')' : '';
            $paymentsRows .= sprintf(
                '<tr><td>%s%s</td><td class="num">%s</td></tr>',
                $e($payment->method->label()),
                $ref,
                $e($payment->amount->formatWithSymbol()),
            );
        }

        $voidBanner = $sale->isVoided()
            ? sprintf('<div class="void-banner">*** COMPROBANTE ANULADO ***<br><small>%s</small></div>', $e($sale->voidReason() ?? ''))
            : '';

        $rifBlock = $config->showRif
            ? sprintf('<p>%s<br>RIF: %s</p>', $e($fiscal->legalName), $e($fiscal->rif->value))
            : '';

        $rateRow = $config->showExchangeRate
            ? sprintf('<tr><td>Tasa cambio:</td><td class="num">Bs. %s / USD</td></tr>', $e($sale->appliedRate()->toDecimalString()))
            : '';

        $customerRow = $customer !== null
            ? sprintf('<tr><td>Cliente:</td><td class="num">%s (%s)</td></tr>', $e($customer->fullName()), $e($customer->documentId()))
            : '';

        $changeRow = $sale->changeUsd()->isPositive()
            ? sprintf('<tr><td>Vuelto USD:</td><td class="num">USD %s</td></tr>', $e($sale->changeUsd()->toDecimalString()))
            : '';

        $headerBlock = $config->headerText !== ''
            ? sprintf('<p class="note">%s</p>', $e($config->headerText))
            : '';

        $footerBlock = $config->footerText !== ''
            ? sprintf('<p class="footer">%s</p>', $e($config->footerText))
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Ticket {$e($sale->invoiceNumber())}</title>
    <style>
        @page { size: {$paperMm}mm auto; margin: 2mm; }
        body { font-family: "Courier New", Courier, monospace; width: {$paperMm}mm; margin: 0 auto; padding: 6px; color: #111; font-size: 12px; }
        header { text-align: center; border-bottom: 1px dashed #333; padding-bottom: 6px; margin-bottom: 6px; }
        h1 { font-size: 15px; margin: 0 0 4px; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; margin: 6px 0; }
        td { padding: 3px 0; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        .divider { border-top: 1px dashed #333; }
        .totals td { font-weight: 700; font-size: 13px; }
        .void-banner { background: #fee2e2; color: #991b1b; text-align: center; font-weight: 700; padding: 6px; margin: 6px 0; border: 1px solid #991b1b; }
        .footer { text-align: center; border-top: 1px dashed #333; padding-top: 6px; margin-top: 8px; }
        .print-btn { display: block; width: 100%; margin-top: 12px; padding: 8px; background: #0f766e; color: #fff; border: 0; border-radius: 6px; cursor: pointer; font-weight: 600; }
        @media print { .print-btn { display: none; } }
    </style>
</head>
<body>
    <header>
        <h1>{$e($tenant->businessName())}</h1>
        {$rifBlock}
        <p>{$e($fiscal->fiscalAddress)}<br>Tel: {$e($fiscal->phone->e164)}</p>
        {$headerBlock}
    </header>
    {$voidBanner}
    <table>
        <tr><td>Comprobante:</td><td class="num"><strong>{$e($sale->invoiceNumber())}</strong></td></tr>
        <tr><td>Fecha:</td><td class="num">{$e($sale->createdAt()->format('d/m/Y H:i'))}</td></tr>
        {$rateRow}
        {$customerRow}
    </table>
    <table class="divider">
        {$itemsRows}
    </table>
    <table class="divider totals">
        <tr><td>TOTAL USD:</td><td class="num">USD {$e($sale->totalUsd()->toDecimalString())}</td></tr>
        <tr><td>TOTAL VES:</td><td class="num">Bs. {$e($sale->totalVes()->toDecimalString())}</td></tr>
        {$changeRow}
    </table>
    <table class="divider">
        <tr><td colspan="2"><strong>PAGOS RECIBIDOS</strong></td></tr>
        {$paymentsRows}
    </table>
    {$footerBlock}
    <button type="button" class="print-btn" onclick="window.print()">Imprimir comprobante</button>
</body>
</html>
HTML;
    }

    private function center(string $text, int $width): string
    {
        $len = mb_strlen($text);

        if ($len >= $width) {
            return mb_substr($text, 0, $width);
        }

        $pad = intdiv($width - $len, 2);

        return str_repeat(' ', $pad) . $text;
    }

    private function pair(string $left, string $right, int $width): string
    {
        $space = $width - mb_strlen($left) - mb_strlen($right);

        if ($space < 1) {
            return mb_substr($left, 0, max(1, $width - mb_strlen($right) - 1)) . ' ' . $right;
        }

        return $left . str_repeat(' ', $space) . $right;
    }
}
