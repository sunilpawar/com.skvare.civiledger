<?php
/**
 * CiviLedger - Refund / Reversal Integrity Checker
 *
 * Three categories of refund anomalies:
 *   1. No Reversal        — contribution_status_id=7 but no negative financial_trxn linked
 *   2. Amount Mismatch    — status=Refunded but payment trxns do not net to zero
 *   3. Orphaned Reversal  — negative payment trxn on a non-refunded contribution whose
 *                           net payments do not match its status (see getOrphanedReversal)
 *
 * @package com.skvare.civiledger
 */
class CRM_Civiledger_BAO_RefundIntegrityChecker {

  public static function runCheck(array $filters = []): array {
    return [
      'no_reversal'       => self::getNoReversal($filters),
      'amount_mismatch'   => self::getAmountMismatch($filters),
      'orphaned_reversal' => self::getOrphanedReversal($filters),
    ];
  }

  // -----------------------------------------------------------------------
  // Issue 1: Refunded contributions with no negative financial transaction
  // -----------------------------------------------------------------------

  public static function getNoReversal(array $filters = []): array {
    [$sql, $params] = self::noReversalSql($filters);
    return self::fetchCapped($sql, $params, 'c.receive_date DESC');
  }

  private static function noReversalSql(array $filters): array {
    [$where, $params] = self::buildWhere('c', $filters);
    $refunded = CRM_Civiledger_BAO_Utils::contributionStatusId('Refunded');
    $sql = "
      SELECT
        c.id                AS contribution_id,
        c.total_amount,
        c.currency,
        c.receive_date,
        c.trxn_id           AS transaction_id,
        ct.id               AS contact_id,
        ct.display_name     AS contact_name,
        ft.name             AS financial_type_name,
        pi.label            AS payment_instrument
      FROM civicrm_contribution c
      INNER JOIN civicrm_contact ct ON ct.id = c.contact_id
      LEFT  JOIN civicrm_financial_type ft ON ft.id = c.financial_type_id
      LEFT  JOIN civicrm_option_value pi
               ON pi.value = c.payment_instrument_id
              AND pi.option_group_id = (
                    SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument'
                  )
      WHERE c.contribution_status_id = {$refunded}
        AND c.is_test = 0
        AND NOT EXISTS (
          SELECT 1
          FROM civicrm_entity_financial_trxn eft2
          INNER JOIN civicrm_financial_trxn ft2 ON ft2.id = eft2.financial_trxn_id
          WHERE eft2.entity_table = 'civicrm_contribution'
            AND eft2.entity_id = c.id
            AND ft2.total_amount < 0
        )
        {$where}
    ";
    return [$sql, $params];
  }

  // -----------------------------------------------------------------------
  // Issue 2: Refunded contributions whose payments do not net to zero
  // -----------------------------------------------------------------------

  /**
   * A fully refunded contribution's payment trxns (is_payment=1) must net to 0.
   * gap_amount = net still held: > 0 under-refunded, < 0 over-refunded.
   * Comparing the net (not just the sum of negatives) means repeated
   * charge/refund cycles that cancel out are not flagged.
   */
  public static function getAmountMismatch(array $filters = []): array {
    [$sql, $params] = self::amountMismatchSql($filters);
    return self::fetchCapped($sql, $params, 'ABS(gap_amount) DESC');
  }

  private static function amountMismatchSql(array $filters): array {
    [$where, $params] = self::buildWhere('c', $filters);
    $refunded = CRM_Civiledger_BAO_Utils::contributionStatusId('Refunded');
    $sql = "
      SELECT
        c.id                AS contribution_id,
        c.total_amount      AS original_amount,
        c.currency,
        c.receive_date,
        c.trxn_id           AS transaction_id,
        ct.id               AS contact_id,
        ct.display_name     AS contact_name,
        ft.name             AS financial_type_name,
        pi.label            AS payment_instrument,
        pay.gross_paid,
        pay.refunded        AS refund_amount,
        pay.net_paid        AS gap_amount
      FROM civicrm_contribution c
      INNER JOIN civicrm_contact ct ON ct.id = c.contact_id
      LEFT  JOIN civicrm_financial_type ft ON ft.id = c.financial_type_id
      LEFT  JOIN civicrm_option_value pi
               ON pi.value = c.payment_instrument_id
              AND pi.option_group_id = (
                    SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument'
                  )
      " . self::paymentTotalsJoinSql("cx.contribution_status_id = {$refunded}") . "
      WHERE c.contribution_status_id = {$refunded}
        AND c.is_test = 0
        AND pay.reversal_count > 0
        AND ABS(pay.net_paid) > 0.01
        {$where}
    ";
    return [$sql, $params];
  }

  // -----------------------------------------------------------------------
  // Issue 3: Reversal on a non-refunded contribution that leaves the
  //          payments out of line with the contribution status
  // -----------------------------------------------------------------------

  /**
   * Expected net payments by status: Completed = total_amount; Cancelled /
   * Failed = 0; any other status = between 0 and total_amount. A reversal +
   * re-post pair on a Completed contribution (e.g. +X, -X, +X) nets to the
   * total and is not flagged, nor is a negative-amount adjustment contribution
   * whose payment equals its (negative) total.
   */
  public static function getOrphanedReversal(array $filters = []): array {
    [$sql, $params] = self::orphanedReversalSql($filters);
    return self::fetchCapped($sql, $params, 'latest_reversal_date DESC');
  }

  private static function orphanedReversalSql(array $filters): array {
    [$where, $params] = self::buildWhere('c', $filters);
    $refunded  = CRM_Civiledger_BAO_Utils::contributionStatusId('Refunded');
    $completed = CRM_Civiledger_BAO_Utils::contributionStatusId('Completed');
    $zeroNet   = implode(',', array_filter([
      CRM_Civiledger_BAO_Utils::contributionStatusId('Cancelled'),
      CRM_Civiledger_BAO_Utils::contributionStatusId('Failed'),
    ])) ?: '0';
    $sql = "
      SELECT
        c.id                       AS contribution_id,
        c.total_amount             AS original_amount,
        c.currency,
        c.receive_date,
        c.contribution_status_id,
        cs.label                   AS status_label,
        ct.id                      AS contact_id,
        ct.display_name            AS contact_name,
        ft.name                    AS financial_type_name,
        pay.reversal_count,
        pay.refunded               AS total_reversed,
        pay.net_paid,
        pay.latest_reversal_date
      FROM civicrm_contribution c
      INNER JOIN civicrm_contact ct ON ct.id = c.contact_id
      LEFT  JOIN civicrm_financial_type ft ON ft.id = c.financial_type_id
      LEFT  JOIN civicrm_option_value cs
               ON cs.value = c.contribution_status_id
              AND cs.option_group_id = (
                    SELECT id FROM civicrm_option_group WHERE name = 'contribution_status'
                  )
      " . self::paymentTotalsJoinSql("cx.contribution_status_id <> {$refunded}") . "
      WHERE c.contribution_status_id <> {$refunded}
        AND c.is_test = 0
        AND pay.reversal_count > 0
        AND CASE
              WHEN c.contribution_status_id = {$completed}
                THEN ABS(pay.net_paid - c.total_amount) > 0.01
              WHEN c.contribution_status_id IN ({$zeroNet})
                THEN ABS(pay.net_paid) > 0.01
              ELSE pay.net_paid < LEAST(0, c.total_amount) - 0.01
                OR pay.net_paid > GREATEST(0, c.total_amount) + 0.01
            END
        {$where}
    ";
    return [$sql, $params];
  }

  /**
   * Summary counts and dollar totals over the full result sets
   * (the detail lists are capped at 500 rows).
   */
  public static function getSummary(array $filters = []): array {
    $defs = [
      'no_reversal'       => [self::noReversalSql($filters),       'total_amount'],
      'amount_mismatch'   => [self::amountMismatchSql($filters),   'gap_amount'],
      'orphaned_reversal' => [self::orphanedReversalSql($filters), 'total_reversed'],
    ];
    $counts = $totals = [];
    foreach ($defs as $key => [[$sql, $params], $amountCol]) {
      $row = CRM_Core_DAO::executeQuery(
        "SELECT COUNT(*) AS n, COALESCE(SUM({$amountCol}), 0) AS amt FROM ({$sql}) t", $params
      )->fetchAll()[0] ?? [];
      $counts[$key] = (int) ($row['n'] ?? 0);
      $totals[$key] = (float) ($row['amt'] ?? 0);
    }
    $counts['total'] = array_sum($counts);
    return ['counts' => $counts, 'totals' => $totals];
  }

  // -----------------------------------------------------------------------
  // Helpers
  // -----------------------------------------------------------------------

  /**
   * Per-contribution payment totals (is_payment=1 trxns only), restricted to
   * contributions matching $contribCondition (alias cx) to keep the aggregate small.
   */
  private static function paymentTotalsJoinSql(string $contribCondition): string {
    return "
      INNER JOIN (
        SELECT eft.entity_id                                                    AS contribution_id,
               SUM(t.total_amount)                                              AS net_paid,
               SUM(CASE WHEN t.total_amount > 0 THEN t.total_amount ELSE 0 END)  AS gross_paid,
               SUM(CASE WHEN t.total_amount < 0 THEN -t.total_amount ELSE 0 END) AS refunded,
               SUM(t.total_amount < 0)                                          AS reversal_count,
               MAX(CASE WHEN t.total_amount < 0 THEN t.trxn_date END)           AS latest_reversal_date
        FROM civicrm_entity_financial_trxn eft
        INNER JOIN civicrm_financial_trxn t ON t.id = eft.financial_trxn_id AND t.is_payment = 1
        INNER JOIN civicrm_contribution cx  ON cx.id = eft.entity_id AND cx.is_test = 0 AND {$contribCondition}
        WHERE eft.entity_table = 'civicrm_contribution'
        GROUP BY eft.entity_id
      ) pay ON pay.contribution_id = c.id";
  }

  private static function fetchCapped(string $sql, array $params, string $orderBy): array {
    return self::addContribUrl(
      CRM_Core_DAO::executeQuery("{$sql} ORDER BY {$orderBy} LIMIT 500", $params)->fetchAll()
    );
  }

  private static function buildWhere(string $alias, array $filters): array {
    $where  = '';
    $params = [];
    $i      = 1;
    if (!empty($filters['date_from'])) {
      $where .= " AND {$alias}.receive_date >= %{$i}";
      $params[$i++] = [$filters['date_from'] . ' 00:00:00', 'String'];
    }
    if (!empty($filters['date_to'])) {
      $where .= " AND {$alias}.receive_date <= %{$i}";
      $params[$i++] = [$filters['date_to'] . ' 23:59:59', 'String'];
    }
    if (!empty($filters['financial_type_id'])) {
      $where .= " AND {$alias}.financial_type_id = %{$i}";
      $params[$i++] = [(int) $filters['financial_type_id'], 'Integer'];
    }
    return [$where, $params];
  }

  private static function addContribUrl(array $rows): array {
    foreach ($rows as &$row) {
      $row['contribution_url'] = CRM_Civiledger_BAO_Utils::getAuditTrailUrl((int) $row['contribution_id']);
    }
    return $rows;
  }

}
