<?php

/**
 * CiviLedger - Shared utility methods used across all features.
 *
 * @package  com.skvare.civiledger
 */
class CRM_Civiledger_BAO_Utils {

  /**
   * Get all financial accounts as id => name array.
   */
  public static function getFinancialAccounts(): array {
    $accounts = [];
    $dao = CRM_Core_DAO::executeQuery(
      "SELECT id, name, financial_account_type_id, is_active FROM civicrm_financial_account ORDER BY name"
    );
    while ($dao->fetch()) {
      $accounts[$dao->id] = $dao->name;
    }
    return $accounts;
  }

  /**
   * Get financial account type label.
   */
  public static function getAccountTypeName(int $typeId): string {
    $types = CRM_Core_PseudoConstant::get('CRM_Financial_DAO_FinancialAccount', 'financial_account_type_id');
    return $types[$typeId] ?? 'Unknown';
  }

  /**
   * Get contribution status label.
   */
  public static function getContributionStatusName(int $statusId): string {
    $statuses = CRM_Contribute_PseudoConstant::contributionStatus();
    return $statuses[$statusId] ?? 'Unknown';
  }

  /**
   * Get contact display name by ID.
   */
  public static function getContactName(int $contactId): string {
    return CRM_Core_DAO::getFieldValue('CRM_Contact_DAO_Contact', $contactId, 'display_name') ?? "Contact #$contactId";
  }

  /**
   * Format currency amount.
   */
  public static function formatMoney(float $amount, string $currency = 'USD'): string {
    return CRM_Utils_Money::format($amount, $currency);
  }

  /**
   * Log an action taken by CiviLedger for audit purposes.
   */
  public static function logAction(string $action, int $contributionId, string $detail, int $userId = NULL): void {
    if (!$userId) {
      $session = CRM_Core_Session::singleton();
      $userId = $session->get('userID');
    }
    CRM_Core_DAO::executeQuery(
      "INSERT INTO civicrm_log (entity_table, entity_id, modified_id, modified_date, data)
       VALUES ('civicrm_contribution', %1, %2, NOW(), %3)",
      [
        1 => [$contributionId, 'Integer'],
        2 => [$userId ?: 0, 'Integer'],
        3 => ["CiviLedger [$action]: $detail", 'String'],
      ]
    );
  }

  /**
   * Get payment instrument label.
   */
  public static function getPaymentInstrumentName(int $instrumentId): string {
    $instruments = CRM_Contribute_PseudoConstant::paymentInstrument();
    return $instruments[$instrumentId] ?? "Instrument #$instrumentId";
  }

  /**
   * Build a contribution URL.
   */
  public static function getContributionUrl(int $contributionId): string {
    return CRM_Utils_System::url('civicrm/contact/view/contribution',
      "reset=1&id=$contributionId&action=view");
  }

  /**
   * Build an audit trail URL for a contribution.
   */
  public static function getAuditTrailUrl(int $contributionId): string {
    return CRM_Utils_System::url('civicrm/civiledger/audit-trail',
      "reset=1&contribution_id=$contributionId");
  }

  /**
   * First day (Y-m-d) of the month $monthsAgo months before the current month.
   *
   * Use instead of date('Y-m-01', strtotime("-N months")): relative month
   * arithmetic from the 29th-31st overflows into the following month
   * (e.g. "-1 month" on Mar 31 = Mar 3), duplicating and skipping months.
   */
  public static function monthStart(int $monthsAgo): string {
    $d = new DateTime('first day of this month');
    if ($monthsAgo) {
      $d->modify("-{$monthsAgo} months");
    }
    return $d->format('Y-m-01');
  }

  /**
   * Last day (Y-m-d) of the month $monthsAgo months before the current month.
   */
  public static function monthEnd(int $monthsAgo): string {
    return date('Y-m-t', strtotime(self::monthStart($monthsAgo)));
  }

  /**
   * Contribution status value for a machine name (Completed, Pending, ...).
   */
  public static function contributionStatusId(string $name): int {
    return (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $name);
  }

  /**
   * Recurring-series status value for a machine name (In Progress, Cancelled, ...).
   */
  public static function recurStatusId(string $name): int {
    return (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_ContributionRecur', 'contribution_status_id', $name);
  }

  /**
   * Comma-separated recur status values for SQL IN(), from machine names.
   */
  public static function recurStatusIdList(array $names): string {
    $ids = array_filter(array_map([self::class, 'recurStatusId'], $names));
    return $ids ? implode(',', $ids) : '0';
  }

  /**
   * SQL condition: a contribution in this state is expected to have a
   * contribution-side financial_trxn (payment, refund or pay-later AR posting).
   * Pending/Failed online payments and cancelled unpaid ones legitimately have none.
   */
  public static function trxnExpectedSql(string $alias = 'c'): string {
    $paid = implode(',', array_filter([
      self::contributionStatusId('Completed'),
      self::contributionStatusId('Partially paid'),
      self::contributionStatusId('Refunded'),
    ]));
    $pending = self::contributionStatusId('Pending');
    return "({$alias}.contribution_status_id IN ({$paid})"
      . " OR ({$alias}.contribution_status_id = {$pending} AND {$alias}.is_pay_later = 1))";
  }

  /**
   * SQL expression: frequency-normalised monthly value of a recurring series.
   */
  public static function monthlyValueSql(string $alias = 'cr'): string {
    return "CASE {$alias}.frequency_unit
          WHEN 'month' THEN {$alias}.amount / {$alias}.frequency_interval
          WHEN 'year'  THEN {$alias}.amount / ({$alias}.frequency_interval * 12.0)
          WHEN 'week'  THEN {$alias}.amount * 52.0 / (12.0 * {$alias}.frequency_interval)
          WHEN 'day'   THEN {$alias}.amount * 365.0 / (12.0 * {$alias}.frequency_interval)
          ELSE {$alias}.amount
        END";
  }

  /**
   * SQL condition excluding financial_trxn rows that should not count as
   * income/refunds: trxns of test contributions, and the reversal/correction
   * pairs written by the Account Correction tool (they net to zero).
   */
  public static function reportableTrxnSql(string $alias = 'ft'): string {
    return "COALESCE({$alias}.trxn_id, '') NOT LIKE 'REVERSAL-%'
        AND COALESCE({$alias}.trxn_id, '') NOT LIKE 'CORRECTION-%'
        AND NOT EXISTS (
          SELECT 1 FROM civicrm_entity_financial_trxn eft_t
          INNER JOIN civicrm_contribution c_t ON c_t.id = eft_t.entity_id AND c_t.is_test = 1
          WHERE eft_t.entity_table = 'civicrm_contribution' AND eft_t.financial_trxn_id = {$alias}.id
        )";
  }

}
