<?php

namespace App\Services;

use App\Enums\PhysioLedgerTransactionType;
use App\Models\PhysioLedgerEntry;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

class PhysioLedgerExportService
{
    /**
     * Query and map actual money transactions for the given date range.
     *
     * @return array{rows: array<int, array<string, mixed>>, summary: array{from_date: string, to_date: string, total_transactions: int, total_debit: float, total_credit: float, net_balance: float}}
     */
    public function getExportData(string $fromDate, string $toDate): array
    {
        /** @var Collection<int, PhysioLedgerEntry> $entries */
        $entries = PhysioLedgerEntry::query()
            ->with(['patient', 'createdBy', 'reversedEntry'])
            ->whereDate('transaction_date', '>=', $fromDate)
            ->whereDate('transaction_date', '<=', $toDate)
            ->whereIn('transaction_type', [
                PhysioLedgerTransactionType::PaymentReceived->value,
                PhysioLedgerTransactionType::Refund->value,
                PhysioLedgerTransactionType::Reversal->value,
            ])
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $rows = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($entries as $entry) {
            $mapping = $this->mapDebitCredit($entry);
            if ($mapping === null) {
                continue;
            }

            $debit = $mapping['debit'];
            $credit = $mapping['credit'];

            if ($debit !== null) {
                $totalDebit = round($totalDebit + $debit, 2);
            }
            if ($credit !== null) {
                $totalCredit = round($totalCredit + $credit, 2);
            }

            $rows[] = [
                'transaction_date' => $entry->transaction_date?->format('Y-m-d') ?? '',
                'reference_number' => $entry->reference_number ?? '',
                'patient_name' => $entry->patient?->name ?? '',
                'patient_code' => $entry->patient?->patient_code ?? '',
                'referral_id' => $entry->referral_id ? (string) $entry->referral_id : '',
                'transaction_type' => $entry->transaction_type->value,
                'debit' => $debit,
                'credit' => $credit,
                'payment_method' => $entry->payment_method?->value ?? '',
                'payment_reference' => $entry->payment_reference ?? '',
                'description' => $entry->description ?? '',
                'recorded_by' => $entry->createdBy?->name ?? '',
            ];
        }

        return [
            'rows' => $rows,
            'summary' => [
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'total_transactions' => count($rows),
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'net_balance' => round($totalCredit - $totalDebit, 2),
            ],
        ];
    }

    /**
     * Determine Debit/Credit amounts from the hospital's perspective.
     *
     * @return array{debit: float|null, credit: float|null}|null
     */
    public function mapDebitCredit(PhysioLedgerEntry $entry): ?array
    {
        $amount = round((float) $entry->amount, 2);

        if ($entry->transaction_type === PhysioLedgerTransactionType::PaymentReceived) {
            return ['debit' => null, 'credit' => $amount];
        }

        if ($entry->transaction_type === PhysioLedgerTransactionType::Refund) {
            return ['debit' => $amount, 'credit' => null];
        }

        if ($entry->transaction_type === PhysioLedgerTransactionType::Reversal) {
            $originalType = $entry->reversedEntry?->transaction_type;

            if ($originalType === PhysioLedgerTransactionType::PaymentReceived) {
                return ['debit' => $amount, 'credit' => null];
            }

            if ($originalType === PhysioLedgerTransactionType::Refund) {
                return ['debit' => null, 'credit' => $amount];
            }
        }

        return null;
    }

    /**
     * Generate an XLSX file in a temporary path and return its path.
     */
    public function generateXlsx(string $fromDate, string $toDate): string
    {
        $data = $this->getExportData($fromDate, $toDate);
        $tempPath = tempnam(sys_get_temp_dir(), 'physio_ledger_').'.xlsx';

        $options = new Options;
        $options->setColumnWidth(16, 1);
        $options->setColumnWidth(22, 2);
        $options->setColumnWidth(24, 3);
        $options->setColumnWidth(18, 4);
        $options->setColumnWidth(12, 5);
        $options->setColumnWidth(18, 6);
        $options->setColumnWidth(15, 7);
        $options->setColumnWidth(15, 8);
        $options->setColumnWidth(16, 9);
        $options->setColumnWidth(20, 10);
        $options->setColumnWidth(36, 11);
        $options->setColumnWidth(22, 12);

        $writer = new Writer($options);
        $writer->openToFile($tempPath);

        $sheetView = new SheetView;
        $sheetView->setFreezeRow(4);
        $writer->getCurrentSheet()->setSheetView($sheetView);
        $writer->getCurrentSheet()->setName('Physio Ledger');

        $titleStyle = (new Style)->setFontBold()->setFontSize(14);
        $subtitleStyle = (new Style)->setFontBold()->setFontSize(11);
        $headerStyle = (new Style)
            ->setFontBold()
            ->setBackgroundColor(Color::rgb(241, 245, 249));
        $currencyStyle = (new Style)
            ->setFormat('#,##0.00')
            ->setCellAlignment(CellAlignment::RIGHT);
        $summaryLabelStyle = (new Style)->setFontBold();
        $summaryCurrencyStyle = (new Style)
            ->setFontBold()
            ->setFormat('#,##0.00')
            ->setCellAlignment(CellAlignment::RIGHT);

        $writer->addRow(Row::fromValues(['Physiotherapy Financial Ledger Report'], $titleStyle));
        $writer->addRow(Row::fromValues(["Report Period: {$fromDate} to {$toDate}"], $subtitleStyle));
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValues([
            'Transaction Date',
            'Transaction Reference',
            'Patient Name',
            'Patient File Number',
            'Referral ID',
            'Transaction Type',
            'Debit (₹)',
            'Credit (₹)',
            'Payment Method',
            'Payment Reference',
            'Description',
            'Recorded By',
        ], $headerStyle));

        foreach ($data['rows'] as $row) {
            $cells = [
                Cell::fromValue($row['transaction_date']),
                Cell::fromValue($row['reference_number']),
                Cell::fromValue($row['patient_name']),
                Cell::fromValue($row['patient_code']),
                Cell::fromValue($row['referral_id']),
                Cell::fromValue($row['transaction_type']),
                Cell::fromValue($row['debit'] ?? '', $row['debit'] !== null ? $currencyStyle : null),
                Cell::fromValue($row['credit'] ?? '', $row['credit'] !== null ? $currencyStyle : null),
                Cell::fromValue($row['payment_method']),
                Cell::fromValue($row['payment_reference']),
                Cell::fromValue($row['description']),
                Cell::fromValue($row['recorded_by']),
            ];
            $writer->addRow(new Row($cells));
        }

        $summary = $data['summary'];
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['Summary'], $subtitleStyle));
        $writer->addRow(new Row([
            Cell::fromValue('Report From Date', $summaryLabelStyle),
            Cell::fromValue($summary['from_date']),
        ]));
        $writer->addRow(new Row([
            Cell::fromValue('Report To Date', $summaryLabelStyle),
            Cell::fromValue($summary['to_date']),
        ]));
        $writer->addRow(new Row([
            Cell::fromValue('Total Transactions', $summaryLabelStyle),
            Cell::fromValue($summary['total_transactions']),
        ]));
        $writer->addRow(new Row([
            Cell::fromValue('Total Debit (₹)', $summaryLabelStyle),
            Cell::fromValue($summary['total_debit'], $summaryCurrencyStyle),
        ]));
        $writer->addRow(new Row([
            Cell::fromValue('Total Credit (₹)', $summaryLabelStyle),
            Cell::fromValue($summary['total_credit'], $summaryCurrencyStyle),
        ]));
        $writer->addRow(new Row([
            Cell::fromValue('Net Balance (₹)', $summaryLabelStyle),
            Cell::fromValue($summary['net_balance'], $summaryCurrencyStyle),
        ]));

        $writer->close();

        return $tempPath;
    }
}
