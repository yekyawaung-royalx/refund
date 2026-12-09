<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class GenerateFinanceBranchBankDepositJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected string $accountingDate;
    protected ?string $branch;
    protected ?string $category; // all,cod-payable,cod-not-collect,cod-to-collect,cod-zero
    protected string $exportedBy;

    public $timeout = 1800;
    public $tries = 3;

    public function __construct(string $accountingDate, ?string $branch = null, ?string $category = 'all', string $exportedBy)
    {
        $this->accountingDate = $accountingDate;
        $this->branch        = $branch;
        $this->category      = $category ?? 'all';
        $this->exportedBy    = $exportedBy;
    }

    public function handle()
    {
        $startTime = microtime(true);
        $stageStart = microtime(true);

        $timings = [];

        $jobStatus = 'DONE';
        $errorMessage = null;
        $fileName = null;
        $financeExportId = null;

        $addTiming = function (string $key, float $startedAt) use (&$timings) {
            $elapsed = (microtime(true) - $startedAt) * 1000;

            $timings[$key] = round(
                ($timings[$key] ?? 0) + $elapsed,
                2
            );
        };

        $totalRows = 0;
        try {
            $categories = [
                'cod-payable' => function ($q) {
                    $q->where('u.cod_payable_amount', '>', 0);
                },
                'cod-not-collect' => function ($q) {
                    $q->where('u.cod_total_amount', 0)
                      ->where('u.cod_payable_amount', '<', 0);
                },
                'cod-to-collect' => function ($q) {
                    $q->where('u.cod_total_amount', '>', 0)
                      ->where('u.cod_payable_amount', '<', 0);
                },
                'cod-zero' => function ($q) {
                    $q->where('u.cod_payable_amount', 0);
                },
            ];

            $journalMap = [
                'cod-payable'      => 'CODPL',
                'cod-not-collect'  => 'CODRN',
                'cod-to-collect'   => 'CODRT',
                'cod-zero'         => 'CODZR',
            ];

            $selectedCategories = $this->category === 'all'
                ? $categories
                : [$this->category => $categories[$this->category] ?? null];

            // start prepare_categories log ---------------------------------- //
            $addTiming('01_prepare_categories', $stageStart);
            $stageStart = microtime(true);

            $insertData = [];
            $now = now();

            foreach ($selectedCategories as $categoryName => $condition) {
                if (!$condition) continue;

                $journalCode = $journalMap[$categoryName] ?? 'CODPL';

                // start build_category_query log ---------------------------------- //
                $queryStart = microtime(true);

                $query = DB::table('upload_data as u')
                    ->join('analytics as a', 'u.destination_branch', '=', 'a.reference')
                    ->whereDate('u.accounting_date', $this->accountingDate)
                    ->whereNotNull('a.journal')
                    ->where('u.branch_bank_deposit_export', 0);

                if ($this->branch && $this->branch !== 'ALL') {
                    $query->where('u.destination_branch', $this->branch);
                }

                $condition($query);

                // end build_category_query log ---------------------------------- //
                $addTiming('02_build_category_query', $queryStart);

                // start execute_category_query ---------------------------------- //
                $queryStart = microtime(true);

                $results = $query
                    ->groupBy('a.reference', 'a.journal')
                    ->select(
                        'a.reference',
                        'a.journal',
                        DB::raw('SUM(u.cod_express_income_amount) as cod_express_income'),
                        DB::raw('SUM(u.cod_income_amount) as cod_income'),
                        DB::raw('SUM(u.cod_payable_amount) as cod_payable'),
                        DB::raw('SUM(u.cod_total_amount) as cod_total')
                    )
                    ->get();

                // end execute_category_query ---------------------------------- //
                $addTiming('03_execute_category_query', $queryStart);

                // start build_export_rows log ---------------------------------- //
                $queryStart = microtime(true);
                foreach ($results as $row) {
                    $journalValue   = $journalCode;
                    $accountingDate = $this->accountingDate;
                    $codPayable     = $row->cod_payable ?? 0;

                    // collect valid rows first
                    $rows = [];

                    //COD Express Income Amount
                    if ((float) $row->cod_express_income != 0) {
                        $rows[] = [
                            'account'           => '506030',
                            'partner'           => null,
                            'analytic'          => $row->reference,
                            'date'              => $accountingDate,
                            'due_date'          => $accountingDate,
                            'debit'             => 0,
                            'credit'            => $row->cod_express_income ?? 0,
                            'operation_unit'    => 'OPR',
                            'label'             => $accountingDate.' '.$journalValue.' '.$row->reference.' COD Express Income Amount',
                            //'category'        => $categoryName,
                        ];
                    }

                    //COD Income Amount
                    if ((float) $row->cod_income != 0) {
                        $rows[] = [
                            'account'           => '506032',
                            'partner'           => null,
                            'analytic'          => $row->reference,
                            'date'              => $accountingDate,
                            'due_date'          => $accountingDate,
                            'debit'             => 0,
                            'credit'            => $row->cod_income ?? 0,
                            'operation_unit'    => 'OPR',
                            'label'             => $accountingDate.' '.$journalValue.' '.$row->reference.' COD Income Amount',
                            //'category'        => $categoryName,
                        ];
                    }

                    //COD Payable Amount
                    if ((float) $codPayable != 0) {
                        $rows[] = [
                            'account'           => $codPayable >= 0 ? '355003' : '272750',
                            'partner'           => null,
                            'analytic'          => $row->reference,
                            'date'              => $accountingDate,
                            'due_date'          => $accountingDate,
                            'debit'             => $codPayable < 0 ? abs($codPayable) : 0,
                            'credit'            => $codPayable >= 0 ? $codPayable : 0,
                            'operation_unit'    => 'OPR',
                            'label'             => $accountingDate.' '.$journalValue.' '.$row->reference.' COD Payable Amount',
                            //'category'        => $categoryName,
                        ];
                    }

                    //COD Total
                    if ((float) $row->cod_total != 0) {
                        $rows[] = [
                            'account'           => $row->journal,
                            'partner'           => null,
                            'analytic'          => $row->reference,
                            'date'              => $accountingDate,
                            'due_date'          => $accountingDate,
                            'debit'             => $row->cod_total ?? 0,
                            'credit'            => 0,
                            'operation_unit'    => 'OPR',
                            'label'             => $accountingDate.' '.$journalValue.' '.$row->reference.' COD Total',
                            //'category'        => $categoryName,
                        ];
                    }

                    foreach ($rows as $preparedRow) {
                        $insertData[] = $preparedRow;
                    }
                }

                // end build_export_rows log ---------------------------------- //
                $addTiming('04_build_export_rows', $queryStart);
            }

            $totalRows = count($insertData);
            if (empty($insertData)) {
                $jobStatus = 'NO_DATA';

                $queryStart = microtime(true);

                DB::table('action_logs')->insert([
                    'action'     => 'EXPORT',
                    'keywords'   => 'BRANCH_BANK_DEPOSIT',
                    'user'       => $this->exportedBy,
                    'log'        => "No data found for {$this->accountingDate}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $addTiming('12_save_action_log', $queryStart);

                return;
            }

            // -----------------------------
            // XLSX Export
            // -----------------------------
            $folder = now()->format('Y-m');
            $timestamp = now()->format('Ymd_His');

            $fileName = "branches-deposit-{$this->accountingDate}-{$timestamp}.xlsx";

            $relativePath = "private/finance-reports/{$folder}/{$fileName}";

            $directory = storage_path("app/private/finance-reports/{$folder}");

            if (!is_dir($directory)) {
                mkdir($directory, 0755, true);
            }
            $filePath = "{$directory}/{$fileName}";

            // open create_spreadsheet log
            $queryStart = microtime(true);

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            // Header
            $headers = [
                'Account',
                'Partner',
                'Analytic Account',
                'Date',
                'Due Date',
                'Debit',
                'Credit',
                'Operation Unit',
                'Label',
            ];

            $sheet->fromArray(
                $headers,
                null,
                'A1'
            );
            // close create_spreadsheet log
            $addTiming('05_create_spreadsheet', $queryStart);


            
            // Data
            $rowNumber = 2;
            // open write_excel_rows log
            $queryStart = microtime(true);

            foreach ($insertData as $row) {
                $sheet->setCellValue("A{$rowNumber}", $row['account']);
                $sheet->setCellValue("B{$rowNumber}", $row['partner'] ?? '');
                $sheet->setCellValue("C{$rowNumber}", $row['analytic'] ?? '');
                $sheet->setCellValue("D{$rowNumber}", $row['date']);
                $sheet->setCellValue("E{$rowNumber}", $row['due_date']);

                // force zero display
                $sheet->setCellValue(
                    "F{$rowNumber}",
                    (float) ($row['debit'] ?? 0)
                );

                $sheet->setCellValue(
                    "G{$rowNumber}",
                    (float) ($row['credit'] ?? 0)
                );

                $sheet->setCellValue("H{$rowNumber}", $row['operation_unit']);
                $sheet->setCellValue("I{$rowNumber}", $row['label']);
                $rowNumber++;
            }
            // end write_excel_rows log
            $addTiming('06_write_excel_rows', $queryStart);
            
            $queryStart = microtime(true);
            // auto size columns
            foreach (range('A','I') as $column) {
                $sheet->getColumnDimension($column)
                    ->setAutoSize(true);
            }
            // close auto_size_columns log
            $addTiming('07_auto_size_columns', $queryStart);

            // start save_xlsx_file log
            $queryStart = microtime(true);
            // Save XLSX
            $writer = new Xlsx($spreadsheet);
            $writer->save($filePath);
            // end save_xlsx_file log
            $addTiming('08_save_xlsx_file', $queryStart);
            unset($insertData);

            // -----------------------------
            // Save export record & get id
            // -----------------------------

            // start insert_finance_expor log
            $queryStart = microtime(true);
            $financeExportId = DB::table('finance_exports')->insertGetId([
                'filename' => $fileName,
                'filepath' => $relativePath,
                'report_date' => $this->accountingDate,
                'report_type' => 'branches-deposit',
                'category' => $this->category,
                'filtered' => $this->category ?? 'ALL',
                'total_rows' => $totalRows,
                'duration' => round((microtime(true) - $startTime), 2),
                'exported_by' => $this->exportedBy,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            // end insert_finance_expor log
            $addTiming('09_insert_finance_export', $queryStart);

            // -----------------------------
            // Update upload_data.finance_export
            // -----------------------------

            foreach ($selectedCategories as $categoryName => $condition) {
                $query = DB::table('upload_data as u')
                    ->join('analytics as a', 'u.destination_branch', '=', 'a.reference')
                    ->whereDate('u.accounting_date', $this->accountingDate)
                    ->whereNotNull('a.journal');

                if ($this->branch && $this->branch !== 'ALL') {
                    $query->where('u.destination_branch', $this->branch);
                }

                $condition($query);

                // start fetch_upload_ids log
                $queryStart = microtime(true);
                $uploadIds = $query->pluck('u.id')->toArray();

                // start fetch_upload_ids log
                $addTiming('10_fetch_upload_ids', $queryStart);

                if (!empty($uploadIds)) {
                    // start update_upload_data log
                    $queryStart = microtime(true);

                    DB::table('upload_data')
                        ->whereDate('accounting_date', $this->accountingDate)
                        ->whereIn('id', $uploadIds)
                        ->update(['branch_bank_deposit_export' => $financeExportId]);

                    // end update_upload_data log
                    $addTiming('11_update_upload_data', $queryStart);    
                }
            }

            // start save_action_log
            $queryStart = microtime(true);

            // saved user action logs
            DB::table('action_logs')->insert([
                'action'     => 'EXPORT',
                'keywords'   => 'BRANCH_BANK_DEPOSIT',
                'user'       => $this->exportedBy,
                'log'        => "Branch Bank Deposit report generated. Accounting Date: {$this->accountingDate}, Exported File Name: {$fileName}, Row Count: {$totalRows}",
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // end save_action_log
            $addTiming('12_save_action_log', $queryStart);

            
        } catch (\Throwable $e) {

            $jobStatus = 'FAILED';
            $errorMessage = $e->getMessage();

            throw $e;

        } finally {

            $totalExecutionMs = round(
                (microtime(true) - $startTime) * 1000,
                2
            );

            Log::log(
                $jobStatus === 'FAILED' ? 'error' : 'info',
                'Finance Branch Bank Deposit Job Performance',
                [
                    'job_class' => static::class,
                    'job_status' => $jobStatus,

                    'accounting_date' => $this->accountingDate,
                    'category' => $this->category,
                    'branch' => $this->branch ?? 'ALL',

                    'total_rows' => $totalRows,

                    'exported_file' => $fileName,
                    'finance_export_id' => $financeExportId,

                    'timings_ms' => $timings,

                    'total_execution_ms' => $totalExecutionMs,

                    'error' => $errorMessage,
                ]
            );
        }
    }
}