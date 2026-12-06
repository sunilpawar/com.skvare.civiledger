<?php
/**
 * CiviLedger — Financial Dashboard BAO
 *
 * Provides pre-aggregated data sets for Chart.js visualizations.
 * All heavy SQL lives here; Page class just serialises to JSON for the template.
 */
class CRM_Civiledger_BAO_FinancialDashboard {

  /**
   * Credits and debits grouped by account type — drives the grouped bar chart.
   *
   * @return array  keyed by account-type label, each with credits/debits/balance
   */
  public static function getAccountTypeChart($dateFrom = NULL, $dateTo = NULL): array {
    $balances = CRM_Civiledger_BAO_AccountBalance::getBalances($dateFrom, $dateTo);
    $byType   = [];
    foreach ($balances as $row) {
      $type = $row['account_type'] ?: 'Other';
      if (!isset($byType[$type])) {
        $byType[$type] = ['credits' => 0.0, 'debits' => 0.0, 'balance' => 0.0];
      }
      $byType[$type]['credits'] += (float) $row['total_credits'];
      $byType[$type]['debits']  += (float) $row['total_debits'];
      $byType[$type]['balance'] += (float) $row['balance'];
    }
    // CiviCRM books revenue in civicrm_financial_item, not civicrm_financial_trxn
    // (payments move between asset accounts), so the Revenue bar comes from financial items.
    $byType['Revenue'] = self::getRevenueFromFinancialItems($dateFrom, $dateTo);
    return $byType;
  }

  /**
   * Revenue recognised in civicrm_financial_item on Revenue-type accounts.
   *
   * Only contributions that were actually booked count: Completed, Partially
   * paid, Refunded, Cancelled and pay-later Pending (refunds/cancellations carry
   * their own negative financial items). Failed and abandoned online Pending
   * contributions keep their original financial items and are excluded.
   *
   * @return array {credits, debits, balance} — credits = positive items,
   *   debits = reversals (absolute), balance = net revenue.
   */
  public static function getRevenueFromFinancialItems($dateFrom = NULL, $dateTo = NULL): array {
    $conds  = [];
    $params = [];
    $i = 1;
    if ($dateFrom) {
      $conds[] = "fi.transaction_date >= %{$i}";
      $params[$i++] = [$dateFrom . ' 00:00:00', 'String'];
    }
    if ($dateTo) {
      $conds[] = "fi.transaction_date <= %{$i}";
      $params[$i++] = [$dateTo . ' 23:59:59', 'String'];
    }
    $dateSql   = $conds ? ' AND ' . implode(' AND ', $conds) : '';
    $cancelled = CRM_Civiledger_BAO_Utils::contributionStatusId('Cancelled');
    $booked    = CRM_Civiledger_BAO_Utils::trxnExpectedSql('c') . " OR c.contribution_status_id = {$cancelled}";
    $revenueTypeIds = implode(',', array_map('intval', array_keys(array_filter(
      CRM_Core_OptionGroup::values('financial_account_type', FALSE, FALSE, FALSE, NULL, 'name'),
      fn($name) => $name === 'Revenue'
    )))) ?: '0';

    $row = CRM_Core_DAO::executeQuery("
      SELECT COALESCE(SUM(CASE WHEN fi.amount > 0 THEN fi.amount END), 0)  AS credits,
             COALESCE(SUM(CASE WHEN fi.amount < 0 THEN -fi.amount END), 0) AS debits,
             COALESCE(SUM(fi.amount), 0)                                    AS balance
      FROM civicrm_financial_item fi
      INNER JOIN civicrm_financial_account fa
              ON fa.id = fi.financial_account_id AND fa.financial_account_type_id IN ({$revenueTypeIds})
      INNER JOIN civicrm_line_item li
              ON fi.entity_table = 'civicrm_line_item' AND li.id = fi.entity_id
      INNER JOIN civicrm_contribution c
              ON c.id = li.contribution_id AND c.is_test = 0 AND ({$booked})
      WHERE 1 = 1 {$dateSql}
    ", $params)->fetchAll()[0] ?? [];

    return [
      'credits' => (float) ($row['credits'] ?? 0),
      'debits'  => (float) ($row['debits'] ?? 0),
      'balance' => (float) ($row['balance'] ?? 0),
    ];
  }

  /**
   * Monthly payment totals for the last N months — drives the line chart.
   *
   * @return array  [{label, payments, refunds, net}, …]
   */
  public static function getMonthlyTrend(int $months = 12): array {
    $rows = [];
    $reportable = CRM_Civiledger_BAO_Utils::reportableTrxnSql('ft');
    for ($i = $months - 1; $i >= 0; $i--) {
      $start = CRM_Civiledger_BAO_Utils::monthStart($i);
      $end   = CRM_Civiledger_BAO_Utils::monthEnd($i);
      $label = date('M Y', strtotime($start));

      $payments = (float) CRM_Core_DAO::singleValueQuery(
        "SELECT COALESCE(SUM(ft.total_amount), 0)
         FROM civicrm_financial_trxn ft
         WHERE ft.is_payment = 1 AND ft.total_amount > 0
           AND ft.trxn_date BETWEEN %1 AND %2
           AND {$reportable}",
        [1 => [$start . ' 00:00:00', 'String'], 2 => [$end . ' 23:59:59', 'String']]
      );
      $refunds = (float) CRM_Core_DAO::singleValueQuery(
        "SELECT COALESCE(SUM(ABS(ft.total_amount)), 0)
         FROM civicrm_financial_trxn ft
         WHERE ft.is_payment = 1 AND ft.total_amount < 0
           AND ft.trxn_date BETWEEN %1 AND %2
           AND {$reportable}",
        [1 => [$start . ' 00:00:00', 'String'], 2 => [$end . ' 23:59:59', 'String']]
      );

      $rows[] = [
        'label'    => $label,
        'payments' => $payments,
        'refunds'  => $refunds,
        'net'      => $payments - $refunds,
      ];
    }
    return $rows;
  }

  /**
   * Asset-account breakdown: Cash-on-Hand vs Accounts Receivable — drives the doughnut chart.
   *
   * Heuristic: any Asset account whose name contains 'receivable' / 'ar ' / ' ar'
   * is treated as AR; remaining Asset accounts are Cash/Bank.
   *
   * @return array {cash, ar, revenue, expenses, liability}
   */
  public static function getCashAndAR($dateFrom = NULL, $dateTo = NULL): array {
    $balances = CRM_Civiledger_BAO_AccountBalance::getBalances($dateFrom, $dateTo);
    $totals   = ['cash' => 0.0, 'ar' => 0.0, 'revenue' => 0.0, 'expenses' => 0.0, 'liability' => 0.0];

    foreach ($balances as $row) {
      $type = $row['account_type'] ?? '';
      $bal  = (float) $row['balance'];
      $name = strtolower($row['name']);

      if ($type === 'Asset') {
        if (preg_match('/receivable|\bar\b/', $name)) {
          $totals['ar'] += $bal;
        }
        else {
          $totals['cash'] += $bal;
        }
      }
      elseif ($type === 'Revenue') {
        // Revenue is taken from financial items below, not financial_trxn movements.
        continue;
      }
      elseif ($type === 'Expenses' || $type === 'Cost of Sales') {
        $totals['expenses'] += $bal;
      }
      elseif ($type === 'Liability') {
        $totals['liability'] += $bal;
      }
    }
    $totals['revenue'] = self::getRevenueFromFinancialItems($dateFrom, $dateTo)['balance'];
    return $totals;
  }

  /**
   * Key performance numbers shown in the summary stat cards.
   */
  public static function getKPIs($dateFrom = NULL, $dateTo = NULL): array {
    $dateCondition = '';
    $params = [];
    $i = 1;
    if ($dateFrom) {
      $dateCondition .= " AND ft.trxn_date >= %{$i}";
      $params[$i++] = [$dateFrom . ' 00:00:00', 'String'];
    }
    if ($dateTo) {
      $dateCondition .= " AND ft.trxn_date <= %{$i}";
      $params[$i++] = [$dateTo . ' 23:59:59', 'String'];
    }

    $sql = "
      SELECT
        COUNT(DISTINCT ft.id)                                                  AS total_trxns,
        COALESCE(SUM(CASE WHEN ft.is_payment = 1 AND ft.total_amount > 0
                          THEN ft.total_amount END), 0)                        AS total_income,
        COALESCE(SUM(CASE WHEN ft.is_payment = 1 AND ft.total_amount < 0
                          THEN ABS(ft.total_amount) END), 0)                   AS total_refunds,
        COUNT(DISTINCT CASE WHEN ft.is_payment = 1 AND ft.total_amount < 0
                            THEN ft.id END)                                    AS refund_count
      FROM civicrm_financial_trxn ft
      WHERE " . CRM_Civiledger_BAO_Utils::reportableTrxnSql('ft') . " {$dateCondition}
    ";
    $rows = CRM_Core_DAO::executeQuery($sql, $params)->fetchAll();
    return $rows[0] ?? [];
  }

}
