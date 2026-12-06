<?php
/**
 * CiviLedger - Recurring Contribution Health Monitor Page
 *
 * @package com.skvare.civiledger
 */
class CRM_Civiledger_Page_RecurringHealthMonitor extends CRM_Core_Page {

  public function run() {
    CRM_Utils_System::setTitle(ts('Recurring Contribution Health Monitor'));

    CRM_Core_Resources::singleton()
      ->addStyleFile('com.skvare.civiledger', 'css/civiledger.css')
      ->addScriptFile('com.skvare.civiledger', 'js/civiledger.js')
      ->addScriptFile('com.skvare.civiledger', 'js/chart.umd.min.js');

    $filters = [
      'date_from'             => CRM_Utils_Request::retrieve('date_from', 'String') ?: date('Y-01-01'),
      'date_to'               => CRM_Utils_Request::retrieve('date_to', 'String') ?: date('Y-m-d'),
      'frequency_unit'        => CRM_Utils_Request::retrieve('frequency_unit', 'String') ?: '',
      'payment_instrument_id' => CRM_Utils_Request::retrieve('payment_instrument_id', 'Integer') ?: '',
      'status_id'             => CRM_Utils_Request::retrieve('status_id', 'Integer') ?: '',
      'gap_month'             => CRM_Utils_Request::retrieve('gap_month', 'String') ?: substr(CRM_Civiledger_BAO_Utils::monthStart(1), 0, 7),
    ];

    $results = CRM_Civiledger_BAO_RecurringHealthMonitor::runCheck($filters);

    // Counts over the full result sets; the detail lists in $results are capped at 500 rows.
    $summary = CRM_Civiledger_BAO_RecurringHealthMonitor::getCounts($filters);
    $summary['total'] = array_sum($summary);

    // Chart 1 — Issue Distribution Doughnut
    $doughnutLabels = ['Overdue Series', 'Stuck In Progress', 'Unresolved Failures', 'Orphaned', 'Amount Drift'];
    $doughnutData = array_values(array_diff_key($summary, ['total' => 0]));

    // Chart 2 — Expected vs Actual MRR (12 months)
    $monthly = CRM_Civiledger_BAO_RecurringHealthMonitor::getMonthlyExpectedVsActual(12);

    // Chart 3 — Days overdue buckets
    $buckets = CRM_Civiledger_BAO_RecurringHealthMonitor::getOverdueBucketCounts($filters);
    $bucketLabels = array_keys($buckets);
    $bucketData = array_values($buckets);

    // Chart 4 — Processor failure rate (bar summary)
    $processorRows = CRM_Civiledger_BAO_RecurringHealthMonitor::getFailureRateByProcessor($filters);
    $procLabels = $procRates = [];
    foreach ($processorRows as $p) {
      $procLabels[] = $p['processor_name'];
      $procRates[] = (float) $p['failure_rate'];
    }

    // Chart 5 — Monthly success/failed per processor (line)
    $procMonthly = CRM_Civiledger_BAO_RecurringHealthMonitor::getMonthlyByProcessor(12);

    // Gap analysis — active series with no payment in gap_month
    $gapRows        = CRM_Civiledger_BAO_RecurringHealthMonitor::getMissedExpectedSeries($filters['gap_month']);
    $gapSummary     = CRM_Civiledger_BAO_RecurringHealthMonitor::getMissedExpectedSummary($filters['gap_month']);
    $gapMissedTotal = $gapSummary['total'];

    $paymentInstruments = CRM_Contribute_BAO_Contribution::buildOptions('payment_instrument_id');
    // The filter applies to civicrm_contribution_recur.contribution_status_id (recur status group).
    $statusOptions = CRM_Contribute_BAO_ContributionRecur::buildOptions('contribution_status_id');

    // Core data
    $this->assign('filters', $filters);
    $this->assign('results', $results);
    $this->assign('summary', $summary);
    $this->assign('paymentInstruments', $paymentInstruments);
    $this->assign('statusOptions', $statusOptions);
    $this->assign('cms_type', CIVICRM_UF);
    $this->assign('hasProcessorChart',     count($processorRows) >= 2);
    $this->assign('hasProcessorLineChart', !empty($procMonthly['datasets']));
    $this->assign('gapRows',        $gapRows);
    $this->assign('gapRowsCount',   $gapSummary['count']);
    $this->assign('gapMissedTotal', $gapMissedTotal);

    // Chart data (JSON for template interpolation)
    $this->assign('chartDoughnutLabels', json_encode($doughnutLabels));
    $this->assign('chartDoughnutData', json_encode($doughnutData));
    $this->assign('chartMonthLabels', json_encode($monthly['labels']));
    $this->assign('chartExpected', json_encode($monthly['expected']));
    $this->assign('chartActual', json_encode($monthly['actual']));
    $this->assign('chartBucketLabels', json_encode($bucketLabels));
    $this->assign('chartBucketData', json_encode($bucketData));
    $this->assign('chartProcLabels', json_encode($procLabels));
    $this->assign('chartProcRates', json_encode($procRates));
    $this->assign('chartProcLineLabels', json_encode($procMonthly['labels']));
    $this->assign('chartProcLineDatasets', json_encode($procMonthly['datasets']));

    parent::run();
  }

}
