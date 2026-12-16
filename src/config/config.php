<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Indipay Service Config
    |--------------------------------------------------------------------------
    |   gateway = CCAvenue / PayUMoney / EBS / Citrus / InstaMojo / ZapakPay / Paytm / Mocker
    */

    'gateway' => env('INDIPAY_GATEWAY', 'Mocker'),             // Replace with the name of default gateway you want to use

    'testMode'  => env('INDIPAY_TEST_MODE', true),               // True for Testing the Gateway [For production false]

    'ccavenue' => [                         // CCAvenue Parameters
        'merchantId'  => env('INDIPAY_MERCHANT_ID', ''),
        'accessCode'  => env('INDIPAY_ACCESS_CODE', ''),
        'workingKey' => env('INDIPAY_WORKING_KEY', ''),

        // Should be route address for url() function
        'redirectUrl' => env('INDIPAY_REDIRECT_URL', 'indipay/response'),
        'cancelUrl' => env('INDIPAY_CANCEL_URL', 'indipay/response'),

        'currency' => env('INDIPAY_CURRENCY', 'INR'),
        'language' => env('INDIPAY_LANGUAGE', 'EN'),

        // Order Status Tracker API, used by verify(). Values from the API Implementation Guide in the CCAvenue dashboard.
        // CCAvenue only accepts API calls from IP addresses registered for API access on your account (error 51407 otherwise).
        'statusEndPoint' => env('INDIPAY_CCAVENUE_STATUS_URL', 'https://api.ccavenue.com/apis/servlet/DoWebTrans'),
        'statusTestEndPoint' => env('INDIPAY_CCAVENUE_STATUS_TEST_URL', 'https://apitest.ccavenue.com/apis/servlet/DoWebTrans'),
        'statusApiVersion' => env('INDIPAY_CCAVENUE_STATUS_API_VERSION', '1.1'),
        // order_status values that mean paid, and that mean definitely not paid. Anything else is reported as pending.
        'paidStatuses' => ['Successful', 'Shipped'],
        'failedStatuses' => ['Aborted', 'Unsuccessful', 'Invalid', 'Cancelled', 'Fraud', 'Auto-Cancelled', 'Auto-Reversed', 'Refunded', 'Chargeback', 'System refund'],
    ],

    'payumoney' => [                         // PayUMoney Parameters
        'merchantKey'  => env('INDIPAY_MERCHANT_KEY', ''),
        'salt'  => env('INDIPAY_SALT', ''),
        'workingKey' => env('INDIPAY_WORKING_KEY', ''),

        // Reject a response that leaves out a field covered by its hash, even an empty one
        'strictCallbackFields' => env('INDIPAY_STRICT_CALLBACK_FIELDS', false),

        // Should be route address for url() function
        'successUrl' => env('INDIPAY_SUCCESS_URL', 'indipay/response'),
        'failureUrl' => env('INDIPAY_FAILURE_URL', 'indipay/response'),
    ],

    'ebs' => [                         // EBS Parameters
        'account_id'  => env('INDIPAY_MERCHANT_ID', ''),
        'secretKey' => env('INDIPAY_WORKING_KEY', ''),

        // Hash algorithm selected for the payment page on EBS: md5, sha1 or sha512
        'hashAlgorithm' => env('INDIPAY_EBS_HASH_ALGORITHM', 'md5'),

        // Should be route address for url() function
        'return_url' => env('INDIPAY_SUCCESS_URL', 'indipay/response'),
    ],

    'citrus' => [                         // Citrus Parameters
        'vanityUrl'  => env('INDIPAY_CITRUS_VANITY_URL', ''),
        'secretKey' => env('INDIPAY_WORKING_KEY', ''),

        // Reject a response that leaves out a field covered by its signature, even an empty one
        'strictCallbackFields' => env('INDIPAY_STRICT_CALLBACK_FIELDS', false),

        // Should be route address for url() function
        'returnUrl' => env('INDIPAY_SUCCESS_URL', 'indipay/response'),
        'notifyUrl' => env('INDIPAY_SUCCESS_URL', 'indipay/response'),
    ],

    'instamojo' =>  [
        'api_key' => env('INSTAMOJO_API_KEY',''),
        'auth_token' => env('INSTAMOJO_AUTH_TOKEN',''),
        'redirectUrl' => env('INDIPAY_REDIRECT_URL', 'indipay/response'),
    ],

    'mocker' =>  [
        'service' => env('MOCKER_SERVICE','default'),
        'redirect_url' => env('MOCKER_REDIRECT_URL', 'indipay/response'),
    ],

    'zapakpay' =>  [
        'merchantIdentifier' => env('ZAPAKPAY_MERCHANT_ID',''),
        'secret' => env('ZAPAKPAY_SECRET', ''),
        'returnUrl' => env('ZAPAKPAY_RETURN_URL', 'indipay/response'),
    ],

    'paytm' =>  [
        'MERCHANT_KEY' => env('PAYTM_MERCHANT_KEY',''),
        'MID' => env('PAYTM_MID', ''),
        'CHANNEL_ID' => env('PAYTM_CHANNEL_ID', 'WEB'),
        'WEBSITE' => env('PAYTM_WEBSITE', 'WEBSTAGING'),
        'INDUSTRY_TYPE_ID' => env('PAYTM_INDUSTRY_TYPE_ID', 'Retail'),
        'REDIRECT_URL' => env('PAYTM_REDIRECT_URL', 'indipay/response'),
    ],

    // Add your response link here. In Laravel 5.2+ you may use the VerifyCsrf Middleware.
    'remove_csrf_check' => [
        'indipay/response'
    ],





];
