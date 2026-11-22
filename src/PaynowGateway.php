<?php

declare(strict_types=1);

namespace Refberg\SyliusPaynowPlugin;

final class PaynowGateway
{
    public const FACTORY_NAME = 'refberg_paynow';

    /** Key under which the plugin keeps its data in Payment::$details. */
    public const DETAILS_KEY = 'refberg_paynow';

    public const CONFIG_ENVIRONMENT = 'environment';

    public const CONFIG_API_KEY = 'api_key';

    public const CONFIG_SIGNATURE_KEY = 'signature_key';

    private function __construct()
    {
    }
}
