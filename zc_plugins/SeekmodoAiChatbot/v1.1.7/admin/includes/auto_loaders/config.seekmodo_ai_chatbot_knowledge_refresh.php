<?php
/**
 * Chat knowledge refresh triggers for EZ-Page and define-page saves.
 * Breakpoint 201/202 runs after admin auth and the securityToken check.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

if (class_exists('zcObserverSeekmodoAiChatbotKnowledgeRefresh', false)) {
    return;
}

$autoLoadConfig[201][] = [
    'autoType' => 'class',
    'loadFile' => 'observers/zcObserverSeekmodoAiChatbotKnowledgeRefresh.php',
    'classPath' => DIR_WS_CLASSES,
];

$autoLoadConfig[202][] = [
    'autoType' => 'classInstantiate',
    'className' => 'zcObserverSeekmodoAiChatbotKnowledgeRefresh',
    'objectName' => 'zcObserverSeekmodoAiChatbotKnowledgeRefresh',
];
