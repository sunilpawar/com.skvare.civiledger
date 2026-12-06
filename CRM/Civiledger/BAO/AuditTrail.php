<?php
/**
 * CiviLedger - Feature 3: Financial Audit Trail
 *
 * Shows the complete financial data chain for any contribution:
 *   Contribution → Line Items → Financial Items → Transactions → Accounts
 */
class CRM_Civiledger_BAO_AuditTrail {

  /**
   * Get the full audit trail for a contribution.
   *
   * @param int $contributionId
   * @return array
   */
  public static function getTrail(int $contributionId) {
    $contribution = self::getContribution($contributionId);
    if (!$contribution) {
      return NULL;
    }

    $trail = [
      'contribution' => $contribution,
      'line_items' => [],
      'trxns' => self::getTransactions($contributionId),
      'health' => self::getChainStatus($contributionId),
      'audit_log' => self::getAuditLog($contributionId),
    ];

    $lineItems = self::getLineItems($contributionId);
    $liTotal = 0.0;
    $fiTotal = 0.0;
    $dupDetectionEnabled = (bool) (Civi::settings()->get('civiledger_dup_fi_detection') ?? 1);
    foreach ($lineItems as $li) {
      $liTotal += (float) $li['line_total'];
      $li['financial_items'] = self::getFinancialItemsForLineItem($li['id']);
      $liFiTotal = 0.0;
      foreach ($li['financial_items'] as &$fi) {
        $fi['trxn_links'] = self::getTrxnLinksForFinancialItem($fi['id']);
        $liFiTotal += (float) $fi['amount'];
        $fiTotal  += (float) $fi['amount'];
        // Pre-flag FIs with no financial account — always a candidate regardless of status/amount.
        $fi['is_null_account'] = ($fi['financial_account_id'] === NULL || $fi['financial_account_id'] === '');
      }
      unset($fi);
      $li['fi_total'] = $liFiTotal;

      $hasNullAccount = !empty(array_filter($li['financial_items'], fn($fi) => $fi['is_null_account']));
      $li['has_null_account_fi'] = $hasNullAccount;

      // Detect duplicate financial items (amount-based).
      // Only status_id 1 (Paid) and 2 (Partially paid) are eligible duplicate candidates.
      // status_id 3 (Unpaid) FIs are adjustments/re-posts — never flagged as amount duplicates.
      // Detection can be toggled off in CiviLedger Settings for high-volume sites.
      $lineTotal = (float) $li['line_total'];
      $eligibleFis = array_filter($li['financial_items'], function ($fi) {
        return in_array((int) $fi['status_id'], [1, 2], TRUE);
      });
      $eligibleSum = array_sum(array_column($eligibleFis, 'amount'));
      $hasDuplicates = $dupDetectionEnabled
        && count($eligibleFis) > 1
        && ($eligibleSum - $lineTotal) > 0.01;

      // has_fi_duplicates drives the Action column — true for either condition.
      $li['has_fi_duplicates'] = $hasDuplicates || $hasNullAccount;

      if ($hasDuplicates) {
        // Walk eligible FIs in ID order; keep enough to cover line_total, mark rest as candidates.
        $kept = 0.0;
        foreach ($li['financial_items'] as &$fi) {
          $fiStatus = (int) $fi['status_id'];
          if (!in_array($fiStatus, [1, 2], TRUE)) {
            // Not eligible for amount-based detection; still deletable if account is NULL.
            $fi['is_duplicate_candidate'] = $fi['is_null_account'];
            continue;
          }
          if (round($kept + (float) $fi['amount'], 4) <= round($lineTotal, 4) + 0.01
              && $kept < $lineTotal) {
            $fi['is_duplicate_candidate'] = $fi['is_null_account'];
            $kept += (float) $fi['amount'];
          }
          else {
            $fi['is_duplicate_candidate'] = TRUE;
          }
        }
        unset($fi);
      }
      else {
        foreach ($li['financial_items'] as &$fi) {
          // No amount-based duplicates; still deletable if account is NULL.
          $fi['is_duplicate_candidate'] = $fi['is_null_account'];
        }
        unset($fi);
      }

      $trail['line_items'][] = $li;
    }
    $trail['line_item_total']      = $liTotal;
    $trail['financial_item_total'] = $fiTotal;

    return $trail;
  }

  /**
   * Get contribution details.
   */
  private static function getContribution(int $id) {
    $sql = "
      SELECT c.id, c.contact_id, c.total_amount, c.fee_amount, c.net_amount,
             c.currency, c.receive_date, c.contribution_status_id,
             c.trxn_id, c.invoice_id, c.invoice_number,
             c.tax_amount, c.cancel_date, c.cancel_reason,
             c.source,
             con.display_name AS contact_name,
             ft.name AS financial_type_name,
             pi.label AS payment_instrument,
             cs.label AS status_label
      FROM civicrm_contribution c
      LEFT JOIN civicrm_contact con ON con.id = c.contact_id
      LEFT JOIN civicrm_financial_type ft ON ft.id = c.financial_type_id
      LEFT JOIN civicrm_option_value pi
        ON pi.value = c.payment_instrument_id
        AND pi.option_group_id = (
          SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument'
        )
      LEFT JOIN civicrm_option_value cs
        ON cs.value = c.contribution_status_id
        AND cs.option_group_id = (
          SELECT id FROM civicrm_option_group WHERE name = 'contribution_status'
        )
      WHERE c.id = %1
    ";
    $rows = CRM_Core_DAO::executeQuery($sql, [1 => [$id, 'Integer']])->fetchAll();
    return !empty($rows) ? $rows[0] : NULL;
  }

  /**
   * Get line items for a contribution.
   */
  private static function getLineItems(int $contributionId) {
    $sql = "
      SELECT li.id, li.label, li.qty, li.unit_price, li.line_total,
             li.tax_amount, li.financial_type_id,
             ft.name AS financial_type_name
      FROM civicrm_line_item li
      LEFT JOIN civicrm_financial_type ft ON ft.id = li.financial_type_id
      WHERE li.contribution_id = %1
      ORDER BY li.id
    ";
    return CRM_Core_DAO::executeQuery($sql, [1 => [$contributionId, 'Integer']])->fetchAll();
  }

  /**
   * Get financial items for a line item.
   */
  private static function getFinancialItemsForLineItem(int $lineItemId) {
    $sql = "
      SELECT fi.id, fi.amount, fi.currency, fi.created_date,
             fi.transaction_date, fi.status_id, fi.description,
             fi.financial_account_id,
             fa.name AS account_name, fa.accounting_code,
             fat.label AS account_type_label,
             s.label AS status_label
      FROM civicrm_financial_item fi
      LEFT JOIN civicrm_financial_account fa ON fa.id = fi.financial_account_id
      LEFT JOIN civicrm_option_value fat
        ON fat.value = fa.financial_account_type_id
        AND fat.option_group_id = (
          SELECT id FROM civicrm_option_group WHERE name = 'financial_account_type'
        )
      LEFT JOIN civicrm_option_value s
        ON s.value = fi.status_id
        AND s.option_group_id = (
          SELECT id FROM civicrm_option_group WHERE name = 'financial_item_status'
        )
      WHERE fi.entity_table = 'civicrm_line_item' AND fi.entity_id = %1
      ORDER BY fi.id
    ";
    return CRM_Core_DAO::executeQuery($sql, [1 => [$lineItemId, 'Integer']])->fetchAll();
  }

  /**
   * Get entity_financial_trxn links for a financial item, with full trxn details.
   */
  private static function getTrxnLinksForFinancialItem(int $financialItemId) {
    $sql = "
      SELECT eft.id AS eft_id, eft.amount AS allocated_amount,
             ft.id AS trxn_id, ft.total_amount, ft.trxn_date,
             ft.trxn_id AS processor_trxn_id, ft.is_payment,
             ft.currency, ft.fee_amount,
             fa_from.name AS from_account_name,
             fa_from.id   AS from_account_id,
             fa_to.name   AS to_account_name,
             fa_to.id     AS to_account_id,
             pi.label     AS payment_instrument
      FROM civicrm_entity_financial_trxn eft
      INNER JOIN civicrm_financial_trxn ft ON ft.id = eft.financial_trxn_id
      LEFT JOIN civicrm_financial_account fa_from ON fa_from.id = ft.from_financial_account_id
      LEFT JOIN civicrm_financial_account fa_to   ON fa_to.id   = ft.to_financial_account_id
      LEFT JOIN civicrm_option_value pi
        ON pi.value = ft.payment_instrument_id
        AND pi.option_group_id = (
          SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument'
        )
      WHERE eft.entity_table = 'civicrm_financial_item' AND eft.entity_id = %1
      ORDER BY ft.trxn_date
    ";
    return CRM_Core_DAO::executeQuery($sql, [1 => [$financialItemId, 'Integer']])->fetchAll();
  }

  /**
   * Get all financial transactions linked to a contribution.
   */
  private static function getTransactions(int $contributionId) {
    $sql = "
      SELECT ft.id, ft.total_amount, ft.fee_amount, ft.net_amount,
             ft.trxn_date, ft.trxn_id AS processor_trxn_id,
             ft.is_payment, ft.currency, ft.check_number, ft.pan_truncation,
             ft.status_id,
             ft.card_type_id, ft.payment_instrument_id, ft.payment_processor_id,
             fa_from.name AS from_account_name,
             fa_to.name   AS to_account_name,
             eft.amount   AS allocated_amount,
             cs.label     AS status_label,
             ct.label     AS card_type_label,
             pi.label     AS payment_instrument_label,
             pp.name      AS payment_processor_name
      FROM civicrm_entity_financial_trxn eft
      INNER JOIN civicrm_financial_trxn ft ON ft.id = eft.financial_trxn_id
      LEFT JOIN civicrm_financial_account fa_from ON fa_from.id = ft.from_financial_account_id
      LEFT JOIN civicrm_financial_account fa_to   ON fa_to.id   = ft.to_financial_account_id
      LEFT JOIN civicrm_option_value cs
        ON cs.value = ft.status_id
        AND cs.option_group_id = (SELECT id FROM civicrm_option_group WHERE name = 'contribution_status')
      LEFT JOIN civicrm_option_value ct
        ON ct.value = ft.card_type_id
        AND ct.option_group_id = (SELECT id FROM civicrm_option_group WHERE name = 'accept_creditcard')
      LEFT JOIN civicrm_option_value pi
        ON pi.value = ft.payment_instrument_id
        AND pi.option_group_id = (SELECT id FROM civicrm_option_group WHERE name = 'payment_instrument')
      LEFT JOIN civicrm_payment_processor pp ON pp.id = ft.payment_processor_id
      WHERE eft.entity_table = 'civicrm_contribution' AND eft.entity_id = %1
      ORDER BY ft.trxn_date
    ";
    return CRM_Core_DAO::executeQuery($sql, [1 => [$contributionId, 'Integer']])->fetchAll();
  }

  /**
   * Check integrity of the chain and return status flags.
   */
  private static function getChainStatus(int $contributionId) {
    $status = [
      'has_line_items' => FALSE,
      'has_financial_items' => FALSE,
      'has_eft_contribution' => FALSE,
      'has_eft_fi' => FALSE,
      'has_trxns' => FALSE,
      'amounts_match' => FALSE,
      'is_complete' => FALSE,
    ];

    $status['has_line_items'] = (bool) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_line_item WHERE contribution_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $status['has_financial_items'] = (bool) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_financial_item fi
       INNER JOIN civicrm_line_item li ON fi.entity_table='civicrm_line_item' AND fi.entity_id=li.id
       WHERE li.contribution_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $status['has_eft_contribution'] = (bool) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_entity_financial_trxn
       WHERE entity_table='civicrm_contribution' AND entity_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $status['has_eft_fi'] = (bool) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_entity_financial_trxn eft
       INNER JOIN civicrm_financial_item fi ON eft.entity_table='civicrm_financial_item' AND eft.entity_id=fi.id
       INNER JOIN civicrm_line_item li ON fi.entity_table='civicrm_line_item' AND fi.entity_id=li.id
       WHERE li.contribution_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $status['has_trxns'] = (bool) CRM_Core_DAO::singleValueQuery(
      "SELECT COUNT(*) FROM civicrm_entity_financial_trxn eft
       INNER JOIN civicrm_financial_trxn ft ON ft.id=eft.financial_trxn_id
       WHERE ft.is_payment = 1 AND eft.entity_table='civicrm_contribution'
         AND eft.entity_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $contributionTotal = (float) CRM_Core_DAO::singleValueQuery(
      "SELECT total_amount FROM civicrm_contribution WHERE id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $lineItemTotal = (float) CRM_Core_DAO::singleValueQuery(
      "SELECT COALESCE(SUM(line_total), 0)
       FROM civicrm_line_item
       WHERE contribution_id = %1 AND qty <> 0",
      [1 => [$contributionId, 'Integer']]
    );

    $financialItemTotal = (float) CRM_Core_DAO::singleValueQuery(
      "SELECT COALESCE(SUM(fi.amount), 0)
       FROM civicrm_financial_item fi
       INNER JOIN civicrm_line_item li
              ON fi.entity_table = 'civicrm_line_item' AND fi.entity_id = li.id
       WHERE li.contribution_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $trxnTotal = (float) CRM_Core_DAO::singleValueQuery(
      "SELECT COALESCE(SUM(ft.total_amount), 0)
       FROM civicrm_entity_financial_trxn eft
       INNER JOIN civicrm_financial_trxn ft ON ft.id = eft.financial_trxn_id
       WHERE ft.is_payment = 1 AND eft.entity_table = 'civicrm_contribution'
         AND eft.entity_id = %1",
      [1 => [$contributionId, 'Integer']]
    );

    $status['line_item_diff']      = round(abs($contributionTotal - $lineItemTotal), 4);
    $status['financial_item_diff'] = round(abs($contributionTotal - $financialItemTotal), 4);
    $status['trxn_diff']           = round(abs($contributionTotal - $trxnTotal), 4);

    $status['amounts_match'] = (
      $status['line_item_diff'] < 0.01 &&
      $status['financial_item_diff'] < 0.01 &&
      $status['trxn_diff'] < 0.01
    );

    $status['is_complete'] = $status['has_line_items']
      && $status['has_financial_items']
      && $status['has_eft_contribution']
      && $status['has_eft_fi']
      && $status['has_trxns']
      && $status['amounts_match'];

    return $status;
  }

  /**
   * Get CiviLedger audit log entries for a contribution.
   */
  private static function getAuditLog(int $contributionId) {
    static $tableExists = NULL;
    if ($tableExists === NULL) {
      $tableExists = (bool) CRM_Core_DAO::singleValueQuery(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'civicrm_civiledger_audit_log'"
      );
    }
    if (!$tableExists) {
      return [];
    }
    $sql = "
      SELECT al.id, al.event_type, al.entity_type, al.entity_id,
             al.actor_id, al.logged_at, al.detail, al.entry_hash,
             con.display_name AS performed_by
      FROM civicrm_civiledger_audit_log al
      LEFT JOIN civicrm_contact con ON con.id = al.actor_id
      WHERE (al.entity_type = 'contribution' AND al.entity_id = %1)
         OR (al.entity_type = 'financial_trxn'
             AND al.detail REGEXP %2)
      ORDER BY al.logged_at DESC
    ";
    // contribution_id may be stored as a JSON number or a quoted string; the
    // trailing non-digit stops 7200 from matching 720081.
    $rows = CRM_Core_DAO::executeQuery($sql, [
      1 => [$contributionId, 'Integer'],
      2 => ['"contribution_id":"?' . (int) $contributionId . '[^0-9]', 'String'],
    ])->fetchAll();

    // Decode detail JSON and batch-lookup account names for CORRECTION entries.
    $accountIds = [];
    foreach ($rows as &$row) {
      $row['detail_decoded'] = !empty($row['detail']) ? json_decode($row['detail'], TRUE) : [];
      foreach (['old_from_account_id', 'new_from_account_id', 'old_to_account_id', 'new_to_account_id'] as $k) {
        if (!empty($row['detail_decoded'][$k])) {
          $accountIds[(int) $row['detail_decoded'][$k]] = NULL;
        }
      }
    }
    unset($row);

    if (!empty($accountIds)) {
      $ids = implode(',', array_keys($accountIds));
      $accs = CRM_Core_DAO::executeQuery("SELECT id, name FROM civicrm_financial_account WHERE id IN ({$ids})")->fetchAll();
      foreach ($accs as $acc) {
        $accountIds[(int) $acc['id']] = $acc['name'];
      }
      foreach ($rows as &$row) {
        $d = $row['detail_decoded'];
        $row['old_from_name'] = $accountIds[$d['old_from_account_id'] ?? 0] ?? NULL;
        $row['new_from_name'] = $accountIds[$d['new_from_account_id'] ?? 0] ?? NULL;
        $row['old_to_name']   = $accountIds[$d['old_to_account_id'] ?? 0] ?? NULL;
        $row['new_to_name']   = $accountIds[$d['new_to_account_id'] ?? 0] ?? NULL;
      }
      unset($row);
    }

    return $rows;
  }

  /**
   * Search contributions for the audit trail listing.
   */
  public static function searchContributions(array $params = []) {
    $where = ['c.is_test = 0'];
    $queryParams = [];
    $i = 1;

    if (!empty($params['contact_id'])) {
      $where[] = "c.contact_id = %{$i}";
      $queryParams[$i++] = [(int) $params['contact_id'], 'Integer'];
    }
    if (!empty($params['contribution_id'])) {
      $where[] = "c.id = %{$i}";
      $queryParams[$i++] = [(int) $params['contribution_id'], 'Integer'];
    }
    if (!empty($params['date_from'])) {
      $where[] = "c.receive_date >= %{$i}";
      $queryParams[$i++] = [$params['date_from'] . ' 00:00:00', 'String'];
    }
    if (!empty($params['date_to'])) {
      $where[] = "c.receive_date <= %{$i}";
      $queryParams[$i++] = [$params['date_to'] . ' 23:59:59', 'String'];
    }

    $whereClause = implode(' AND ', $where);
    $limit = (int) ($params['limit'] ?? 25);
    $offset = (int) ($params['offset'] ?? 0);

    $sql = "
      SELECT c.id, c.contact_id, c.total_amount, c.currency,
             c.receive_date, c.contribution_status_id,
             con.display_name AS contact_name,
             ft.name AS financial_type_name
      FROM civicrm_contribution c
      LEFT JOIN civicrm_contact con ON con.id = c.contact_id
      LEFT JOIN civicrm_financial_type ft ON ft.id = c.financial_type_id
      WHERE {$whereClause}
      ORDER BY c.receive_date DESC
      LIMIT {$limit} OFFSET {$offset}
    ";
    return CRM_Core_DAO::executeQuery($sql, $queryParams)->fetchAll();
  }

  /**
   * Delete a duplicate financial item and handle its entity_financial_trxn links.
   *
   * Two deletion modes depending on why the FI is being removed:
   *
   * A) NULL-account FI (financial_account_id IS NULL):
   *    The EFT links may be the only chain connection and must NOT simply be
   *    dropped. Strategy:
   *      1. Find the valid sibling FI (same line item, financial_account_id NOT NULL).
   *      2. Delete any EFT links that would conflict (sibling already owns that trxn).
   *      3. Reassign remaining EFT links to the valid sibling.
   *    This preserves the financial chain while eliminating the malformed FI.
   *
   * B) Amount-based duplicate (financial_account_id IS NOT NULL):
   *    The EFT links are excess records from a double IPN — delete them outright.
   *
   * Safety checks:
   *  - FI must belong to the given contribution (security boundary).
   *  - At least one other FI must remain on the same line item after deletion.
   *
   * @param int $fiId           civicrm_financial_item.id to delete
   * @param int $contributionId owning contribution (used as security check)
   * @return array ['success' => bool, 'eft_deleted' => int, 'eft_reassigned' => int, 'message' => string]
   */
  public static function deleteFinancialItem(int $fiId, int $contributionId): array {
    // Security: verify this FI belongs to a line item of the given contribution.
    $fiRow = CRM_Core_DAO::executeQuery("
      SELECT fi.financial_account_id, li.id AS line_item_id
      FROM civicrm_financial_item fi
      INNER JOIN civicrm_line_item li
        ON fi.entity_table = 'civicrm_line_item' AND fi.entity_id = li.id
      WHERE fi.id = %1 AND li.contribution_id = %2
      LIMIT 1
    ", [
      1 => [$fiId, 'Integer'],
      2 => [$contributionId, 'Integer'],
    ])->fetchAll();

    if (empty($fiRow)) {
      return ['success' => FALSE, 'message' => "Financial item #{$fiId} does not belong to contribution #{$contributionId}."];
    }

    $lineItemId      = (int) $fiRow[0]['line_item_id'];
    $isNullAccount   = ($fiRow[0]['financial_account_id'] === NULL || $fiRow[0]['financial_account_id'] === '');

    // Safety: at least one other FI must remain on this line item after deletion.
    $siblingsCount = (int) CRM_Core_DAO::singleValueQuery("
      SELECT COUNT(*) FROM civicrm_financial_item
      WHERE entity_table = 'civicrm_line_item' AND entity_id = %1 AND id != %2
    ", [
      1 => [$lineItemId, 'Integer'],
      2 => [$fiId, 'Integer'],
    ]);

    if ($siblingsCount < 1) {
      return ['success' => FALSE, 'message' => "Cannot delete financial item #{$fiId} — it is the only one on its line item."];
    }

    $tx = new CRM_Core_Transaction();
    try {
      $eftDeleted    = 0;
      $eftReassigned = 0;
      $siblingFiId   = NULL;

      if ($isNullAccount) {
        // Find the valid sibling (same line item, has a financial account).
        $siblingFiId = (int) CRM_Core_DAO::singleValueQuery("
          SELECT id FROM civicrm_financial_item
          WHERE entity_table = 'civicrm_line_item' AND entity_id = %1
            AND id != %2
            AND financial_account_id IS NOT NULL
          ORDER BY id ASC LIMIT 1
        ", [
          1 => [$lineItemId, 'Integer'],
          2 => [$fiId, 'Integer'],
        ]) ?: NULL;

        if ($siblingFiId) {
          // Step 1: drop EFT links that would conflict (sibling already owns the same trxn).
          $eftDeleted = CRM_Core_DAO::executeQuery("
            DELETE eft FROM civicrm_entity_financial_trxn eft
            INNER JOIN civicrm_entity_financial_trxn eft2
              ON  eft2.entity_table      = 'civicrm_financial_item'
              AND eft2.entity_id         = %1
              AND eft2.financial_trxn_id = eft.financial_trxn_id
            WHERE eft.entity_table = 'civicrm_financial_item'
              AND eft.entity_id    = %2
          ", [
            1 => [$siblingFiId, 'Integer'],
            2 => [$fiId,        'Integer'],
          ])->affectedRows();

          // Step 2: reassign remaining EFT links to the valid sibling.
          $eftReassigned = CRM_Core_DAO::executeQuery("
            UPDATE civicrm_entity_financial_trxn
            SET    entity_id = %1
            WHERE  entity_table = 'civicrm_financial_item' AND entity_id = %2
          ", [
            1 => [$siblingFiId, 'Integer'],
            2 => [$fiId,        'Integer'],
          ])->affectedRows();
        }
        else {
          // No valid sibling exists — all siblings also have NULL accounts; just drop the links.
          $eftDeleted = CRM_Core_DAO::executeQuery("
            DELETE FROM civicrm_entity_financial_trxn
            WHERE entity_table = 'civicrm_financial_item' AND entity_id = %1
          ", [1 => [$fiId, 'Integer']])->affectedRows();
        }
      }
      else {
        // Amount-based duplicate: EFT links are excess records, drop them.
        $eftDeleted = CRM_Core_DAO::executeQuery("
          DELETE FROM civicrm_entity_financial_trxn
          WHERE entity_table = 'civicrm_financial_item' AND entity_id = %1
        ", [1 => [$fiId, 'Integer']])->affectedRows();
      }

      // Delete the financial item itself.
      CRM_Core_DAO::executeQuery(
        "DELETE FROM civicrm_financial_item WHERE id = %1",
        [1 => [$fiId, 'Integer']]
      );

      CRM_Civiledger_BAO_AuditLog::record(
        'DELETE_DUPLICATE_FI',
        'contribution',
        $contributionId,
        [
          'deleted_fi_id'       => $fiId,
          'line_item_id'        => $lineItemId,
          'reason'              => $isNullAccount ? 'NULL financial_account_id' : 'Amount-based duplicate',
          'eft_links_removed'   => $eftDeleted,
          'eft_links_reassigned'=> $eftReassigned,
          'reassigned_to_fi'    => $siblingFiId,
        ]
      );

      $tx->commit();

      $msg = "Financial item #{$fiId} deleted.";
      if ($eftReassigned > 0) {
        $msg .= " {$eftReassigned} EFT link(s) reassigned to financial item #{$siblingFiId}.";
      }
      if ($eftDeleted > 0) {
        $msg .= " {$eftDeleted} conflicting EFT link(s) removed.";
      }

      return [
        'success'        => TRUE,
        'eft_deleted'    => $eftDeleted,
        'eft_reassigned' => $eftReassigned,
        'message'        => $msg,
      ];
    }
    catch (Exception $e) {
      $tx->rollback();
      return ['success' => FALSE, 'message' => 'Error: ' . $e->getMessage()];
    }
  }

}
