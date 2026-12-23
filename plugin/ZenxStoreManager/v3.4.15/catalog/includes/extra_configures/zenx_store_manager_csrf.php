<?php
/**
 * zenX Store Manager API is Bearer-token authenticated and uses no
 * session cookies, so Zen Cart's form CSRF securityToken check does
 * not apply to it. Without this exemption every API POST (push,
 * create order, save template, ...) is redirected to time_out.
 */
// Plugin extra_configures are included inside a FileSystem method,
// so write through $GLOBALS or the value never reaches init_sanitize.
$GLOBALS['csrfBlackListCustom'] = $GLOBALS['csrfBlackListCustom'] ?? [];
$GLOBALS['csrfBlackListCustom'][] = 'zenx_store_manager_api';
