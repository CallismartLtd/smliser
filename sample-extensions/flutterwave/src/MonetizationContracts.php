<?php
/**
 * Monetization contracts class file.
 * 
 * @author Callistus Nwachukwu
 * @package SmliserFlutterwave
 */
declare( strict_types=1 );

namespace SmliserFlutterwave;

use SmartLicenseServer\Monetization\Providers\AdminPurchaseAttestationInterface;
use SmartLicenseServer\Monetization\Providers\AdminPurchaseVerificationInterface;
use SmartLicenseServer\Monetization\Providers\RecoverableInlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\WebhookProviderInterface;

/**
 * The monetization contracts this extension implements.
 */
abstract class MonetizationContracts implements
    AdminPurchaseAttestationInterface,
    AdminPurchaseVerificationInterface,
    RecoverableInlineCheckoutProviderInterface,
    WebhookProviderInterface 
{}