<?php
/**
 * Shared policy for private agent-to-agent RESO information.
 *
 * Import and public display consult the same list. Public listing-agent and
 * office details are deliberately excluded. This does not delete stored data
 * or alter backend-only theme mappings supplied by the SaaS.
 *
 * @package MLSImport
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Default private showing/access fields and remarks; maintain the policy here. */
const MLSIMPORT_AGENT_ONLY_FIELDS = array(
    'ShowingInstructions',
    'ShowingContactName',
    'ShowingContactPhone',
    'ShowingContactPhoneExt',
    'ShowingContactType',
    'LockBoxType',
    'LockBoxLocation',
    'LockBoxSerialNumber',
    'AccessCode',
    'PrivateRemarks',
    'PrivateOfficeRemarks',
);

/**
 * Resolve the private-field policy for this request.
 *
 * Start with the shared defaults, then allow an operator of a genuinely private,
 * agent-authenticated site to override them. The filter provides no authentication;
 * the extension is responsible for restricting access before enabling these fields.
 *
 * @return string[] RESO names excluded from import selection and public details.
 */
function mlsimport_agent_only_fields(): array {
    return function_exists( 'apply_filters' )
        ? (array) apply_filters( 'mlsimport_agent_only_fields', MLSIMPORT_AGENT_ONLY_FIELDS )
        : MLSIMPORT_AGENT_ONLY_FIELDS;
}
