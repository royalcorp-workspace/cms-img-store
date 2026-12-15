<?php

namespace App\Services;

use App\Models\Order\Order;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderExportService
{
    /**
     * Generate PhpSpreadsheet workbook from a filtered orders query.
     */
    public function generateSpreadsheet(Builder $query): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Orders');

        $headers = [
            'NO',
            'ORDER NUMBER',
            'PLATFORM',
            'TANGGAL ORDER',
            'CUSTOMER',
            'EMAIL',
            'NO HP',
            'METODE PEMBAYARAN',
            'STATUS PEMBAYARAN',
            'STATUS ORDER',
            'NO RESI',
            'KURIR',
            'STATUS JDE',
            'NO SO JDE (ZO)',
            'NO INVOICE (RX)',
            'NO RM JDE',
            'SUBTOTAL',
            'DISKON',
            'VOUCHER',
            'ONGKIR',
            'TOTAL',
        ];

        $sheet->fromArray($headers, null, 'A1');

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B2044']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D1D5DB']]],
        ];
        $sheet->getStyle('A1:U1')->applyFromArray($headerStyle);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        $paymentLabels = [
            Order::PAYMENT_UNPAID => 'Unpaid',
            Order::PAYMENT_PAID => 'Paid',
            Order::PAYMENT_FAILED => 'Failed',
            Order::PAYMENT_REFUNDED => 'Refunded',
            Order::PAYMENT_PARTIAL => 'Partial',
        ];
        $statusLabels = [
            Order::STATUS_DRAFT => 'Draft',
            Order::STATUS_PENDING_APPROVAL => 'Ordered',
            Order::STATUS_CONFIRMED => 'Confirmed',
            Order::STATUS_PROCESSING => 'Processing',
            Order::STATUS_SHIPPED => 'Shipped',
            Order::STATUS_DELIVERED => 'Delivered',
            Order::STATUS_CANCELLED => 'Cancelled',
            Order::STATUS_RETURNED => 'Returned',
        ];

        $rowIndex = 2;
        $no = 1;

        (clone $query)->orderByDesc('created_at')->chunk(200, function ($orders) use (&$rowIndex, &$no, $sheet, $paymentLabels, $statusLabels) {
            foreach ($orders as $order) {
                $platformLabel = match ($order->source_platform) {
                    'mobile' => 'Mobile',
                    'pos' => 'POS',
                    default => 'Web',
                };

                $sheet->setCellValue('A' . $rowIndex, $no++);
                $sheet->setCellValueExplicit('B' . $rowIndex, (string) $order->order_number, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('C' . $rowIndex, $platformLabel, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('D' . $rowIndex, $order->created_at ? $order->created_at->format('d/m/Y H:i') : '-', DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('E' . $rowIndex, (string) ($order->customer?->name ?? 'Guest'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('F' . $rowIndex, (string) ($order->customer?->email ?? '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('G' . $rowIndex, (string) ($order->customer?->phone ?? '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('H' . $rowIndex, (string) ($order->payment_method_name ?? '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('I' . $rowIndex, $paymentLabels[(int) $order->payment_status] ?? (string) $order->payment_status, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('J' . $rowIndex, $statusLabels[(int) $order->status] ?? (string) $order->status, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('K' . $rowIndex, (string) ($order->resi ?: '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('L' . $rowIndex, (string) ($order->courier_name ?: '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('M' . $rowIndex, $order->jdePushStatusLabel(), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('N' . $rowIndex, (string) ($order->jde_so_number ?: '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('O' . $rowIndex, (string) ($order->jde_invoice_number ?: '-'), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('P' . $rowIndex, (string) ($order->jde_rm_number ?: '-'), DataType::TYPE_STRING);
                $sheet->setCellValue('Q' . $rowIndex, (float) $order->subtotal);
                $sheet->setCellValue('R' . $rowIndex, (float) $order->discount);
                $sheet->setCellValue('S' . $rowIndex, (float) ($order->product_voucher_discount ?? $order->voucher_nominal ?? 0));
                $sheet->setCellValue('T' . $rowIndex, (float) $order->shipping_cost);
                $sheet->setCellValue('U' . $rowIndex, (float) $order->total);

                $rowIndex++;
            }
        });

        $lastRow = max(2, $rowIndex - 1);
        $sheet->getStyle("Q2:U{$lastRow}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("Q2:U{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("A2:A{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach (range('A', 'U') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return $spreadsheet;
    }

    /**
     * Stream Excel file directly as browser download.
     */
    public function download(Builder $query, ?string $filename = null): StreamedResponse
    {
        $spreadsheet = $this->generateSpreadsheet($query);
        $writer = new Xlsx($spreadsheet);

        $filename = $filename ?: ('Export_Orders_' . date('Ymd_His') . '.xlsx');

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0, no-cache, must-revalidate, proxy-revalidate',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}
