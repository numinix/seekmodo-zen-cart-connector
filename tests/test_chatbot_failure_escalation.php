<?php
declare(strict_types=1);

$library = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot';
require_once $library . '/ChatArchive.php';

$errors = 0;
function failureEscalationCheck(bool $ok, string $label): void
{
    global $errors;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    $errors += $ok ? 0 : 1;
}

$substantivePolicyAnswer = "Our refund policy is as follows:\n"
    . "- You may request a refund within 30 days of delivery for physical products in their original packaging.\n"
    . "- Approved refunds will be returned to the original payment method within 5 business days.\n"
    . "- To cancel an order, please contact us before the order ships. Once an order has shipped, you will need to follow the return process instead.\n"
    . "For more details, you can view our full [Refund and Return Policy](https://shop.example/index.php?main_page=page&id=15).";

failureEscalationCheck(
    !SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure($substantivePolicyAnswer),
    'a substantive policy answer that quotes a contact instruction is not a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure("I couldn't find that order on your account."),
    'an explicit inability answer is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('[Contact us](https://shop.example/index.php?main_page=contact_us)'),
    'a bare Contact us link is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Please contact us.'),
    'a bare contact-us deflection is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Please contact customer support.'),
    'a bare customer-support deflection is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Please contact us for more information.'),
    'a contact-only reply with explanatory wording is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Please contact customer support for help with this request.'),
    'a customer-support-only reply with explanatory wording is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('You can [Contact us](https://shop.example/index.php?main_page=contact_us) for assistance.'),
    'a contact-only reply with introductory wording is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('For help with this request, please contact customer support.'),
    'a contact-only reply with a leading purpose clause is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Please contact customer support so a teammate can look into this for you.'),
    'a contact-only reply with ordinary escalation wording is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure("I don't know. Please contact customer support."),
    'an uncertain contact-only reply is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure("I'm not sure. Please contact us."),
    'an unsure contact-only reply is a bot failure'
);
failureEscalationCheck(
    SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Please contact our support team.'),
    'a possessive support-team deflection is a bot failure'
);
failureEscalationCheck(
    !SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('You can cancel before shipment. Please contact customer support before the order ships; after shipment, use the return process.'),
    'a substantive answer is not a bot failure merely for a support instruction'
);
failureEscalationCheck(
    !SeekmodoAiChatbot\ChatArchive::assistantReplyLooksLikeFailure('Yes, the Front Brake Pad Set fits your selected vehicle. You can contact us if you would like installation help.'),
    'a short substantive answer is not a bot failure merely for mentioning contact'
);

exit($errors === 0 ? 0 : 1);
