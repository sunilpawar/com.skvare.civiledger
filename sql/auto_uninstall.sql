-- CiviLedger - auto_uninstall.sql
-- Drops every table created by auto_install.sql / upgrade_*.sql.
DROP TABLE IF EXISTS `civicrm_civiledger_audit_log`;
DROP TABLE IF EXISTS `civicrm_civiledger_correction_log`;
DROP TABLE IF EXISTS `civicrm_civiledger_repair_log`;
DROP TABLE IF EXISTS `civicrm_civiledger_period_lock`;
