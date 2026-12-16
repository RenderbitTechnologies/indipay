<?php namespace Softon\Indipay\Gateways;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Softon\Indipay\Exceptions\IndipayParametersMissingException;

class CCAvenueGateway implements PaymentGatewayInterface, VerifiesPayments {

    protected $parameters = array();
    protected $defaultParameters = array();
    protected $merchantData = '';
    protected $encRequest = '';
    protected $testMode = false;
    protected $workingKey = '';
    protected $accessCode = '';
    protected $liveEndPoint = 'https://secure.ccavenue.com/transaction/transaction.do?command=initiateTransaction';
    protected $testEndPoint = 'https://test.ccavenue.com/transaction/transaction.do?command=initiateTransaction';
    protected $statusLiveEndPoint = 'https://api.ccavenue.com/apis/servlet/DoWebTrans';
    protected $statusTestEndPoint = 'https://apitest.ccavenue.com/apis/servlet/DoWebTrans';
    protected $statusApiVersion = '1.2';
    protected $paidStatuses = array('Success', 'Successful', 'Shipped');
    protected $failedStatuses = array('Aborted', 'Failure', 'Unsuccessful', 'Invalid', 'Cancelled', 'Fraud', 'Auto-Cancelled', 'Auto-Reversed', 'Refunded', 'Chargeback', 'System refund');
    protected $client;
    public $response = '';

    /**
     * @param \GuzzleHttp\ClientInterface|null $client used by verify(); a default client is created when omitted
     */
    function __construct($client = null)
    {
        $this->client = $client;
        $this->workingKey = Config::get('indipay.ccavenue.workingKey');
        $this->accessCode = Config::get('indipay.ccavenue.accessCode');
        $this->testMode = Config::get('indipay.testMode');
        $this->parameters['merchant_id'] = Config::get('indipay.ccavenue.merchantId');
        $this->parameters['currency'] = Config::get('indipay.ccavenue.currency');
        $this->parameters['redirect_url'] = url(Config::get('indipay.ccavenue.redirectUrl'));
        $this->parameters['cancel_url'] = url(Config::get('indipay.ccavenue.cancelUrl'));
        $this->parameters['language'] = Config::get('indipay.ccavenue.language');

        // Status API settings. Published configs from before 4.2 lack these keys, so fall back to the defaults.
        $this->statusLiveEndPoint = Config::get('indipay.ccavenue.statusEndPoint') ?: $this->statusLiveEndPoint;
        $this->statusTestEndPoint = Config::get('indipay.ccavenue.statusTestEndPoint') ?: $this->statusTestEndPoint;
        $this->statusApiVersion = Config::get('indipay.ccavenue.statusApiVersion') ?: $this->statusApiVersion;
        $paid = Config::get('indipay.ccavenue.paidStatuses');
        if (is_array($paid) && count($paid) > 0) {
            $this->paidStatuses = $paid;
        }
        $failed = Config::get('indipay.ccavenue.failedStatuses');
        if (is_array($failed)) {
            $this->failedStatuses = $failed;
        }

        $this->defaultParameters = $this->parameters;
    }

    public function getStatusEndPoint()
    {
        return $this->testMode ? $this->statusTestEndPoint : $this->statusLiveEndPoint;
    }

    /**
     * Ask CCAvenue's Order Status Tracker API (command orderStatusTracker) what happened to an order.
     *
     * Required: order_id (your order ID, sent to CCAvenue as order_no) and amount (from your own records).
     * Optional: tracking_id (CCAvenue's reference_no), sent only when given.
     *
     * Returns false when order_id or amount is missing (no call is made). Otherwise returns the fields CCAvenue
     * sent for the order, with 'status' set to:
     *   'success' - order_status is one of paidStatuses, order_no is the order asked about, and order_amt equals amount;
     *   'failure' - order_status is one of failedStatuses, or the reply is about another order or another amount;
     *   'pending' - anything else, including Initiated/Awaited, an order_status not listed in either set, an API
     *               error, and a call that failed or could not be read. A pending result says nothing about the
     *               payment: ask again later.
     * CCAvenue's own status field, if any, is kept as 'ccavenue_status'; an error message is in 'error'.
     *
     * @param array $parameters
     * @return array|false
     */
    public function verify($parameters)
    {
        if (!isset($parameters['order_id']) || (string) $parameters['order_id'] === ''
            || !isset($parameters['amount']) || !is_numeric($parameters['amount'])) {
            return false;
        }

        $query = array('order_no' => (string) $parameters['order_id']);
        // An empty reference_no is rejected by CCAvenue, so only send one we have.
        if (isset($parameters['tracking_id']) && (string) $parameters['tracking_id'] !== '') {
            $query['reference_no'] = (string) $parameters['tracking_id'];
        }

        $raw = $this->postStatusRequest($query);
        if ($raw === null) {
            return array('status' => 'pending', 'error' => 'CCAvenue status call failed.');
        }

        $order = $this->readStatusReply($raw);
        if (isset($order['error'])) {
            $order['status'] = 'pending';
            return $order;
        }

        return $this->classify($order, $parameters);
    }

    /**
     * POST the encrypted query to the status API. Returns the reply body, or null on a transport error or non-200.
     */
    protected function postStatusRequest($query)
    {
        $client = $this->client ?: new \GuzzleHttp\Client();
        try {
            $res = $client->request('POST', $this->getStatusEndPoint(), array(
                'form_params' => array(
                    'enc_request' => $this->encrypt(json_encode($query), $this->workingKey),
                    'access_code' => $this->accessCode,
                    'command' => 'orderStatusTracker',
                    'request_type' => 'JSON',
                    'response_type' => 'JSON',
                    'version' => $this->statusApiVersion,
                ),
                'connect_timeout' => 10,
                'timeout' => 30,
            ));
        } catch (\GuzzleHttp\Exception\TransferException $e) {
            Log::warning('Indipay CCAvenue status call failed: '.$e->getMessage());
            return null;
        }
        if ($res->getStatusCode() != 200) {
            Log::warning('Indipay CCAvenue status call returned HTTP '.$res->getStatusCode());
            return null;
        }
        return (string) $res->getBody();
    }

    /**
     * Unwrap the reply. The envelope is form-encoded (status=0&enc_response=...) or JSON; status 1 carries a
     * plain-text error in enc_response. The decrypted body is JSON, wrapped in Order_Status_Result or flat, or
     * the older key=value&... format. Returns the order's fields, or array('error' => ...).
     */
    protected function readStatusReply($raw)
    {
        $raw = trim($raw);
        $envelope = null;
        if ($raw !== '' && $raw[0] === '{') {
            $envelope = json_decode($raw, true);
        }
        if (!is_array($envelope)) {
            parse_str($raw, $envelope);
        }

        $encrypted = isset($envelope['enc_response']) ? $envelope['enc_response']
            : (isset($envelope['encResponse']) ? $envelope['encResponse'] : null);

        if (isset($envelope['status']) && (string) $envelope['status'] === '1') {
            $message = is_string($encrypted) ? trim($encrypted) : 'CCAvenue reported an error.';
            if (isset($envelope['enc_error_code'])) {
                $message .= ' (error code '.$envelope['enc_error_code'].')';
            }
            return array('error' => $message);
        }

        if (!is_string($encrypted)) {
            return array('error' => 'CCAvenue status reply has no enc_response.');
        }
        $encrypted = preg_replace('/\s+/', '', $encrypted);
        if ($encrypted === '' || strlen($encrypted) % 2 !== 0 || !ctype_xdigit($encrypted)) {
            return array('error' => 'CCAvenue status reply could not be decrypted.');
        }
        $decrypted = $this->decrypt($encrypted, $this->workingKey);
        if ($decrypted === false) {
            return array('error' => 'CCAvenue status reply could not be decrypted.');
        }
        $decrypted = trim($decrypted);

        $fields = json_decode($decrypted, true);
        if (is_array($fields)) {
            if (isset($fields['Order_Status_Result']) && is_array($fields['Order_Status_Result'])) {
                $fields = $fields['Order_Status_Result'];
            } elseif (isset($fields['order_status_result']) && is_array($fields['order_status_result'])) {
                $fields = $fields['order_status_result'];
            }
        } else {
            try {
                $this->checkDuplicateKeys($decrypted);
            } catch (IndipayParametersMissingException $e) {
                return array('error' => 'CCAvenue status reply has a duplicate field.');
            }
            parse_str($decrypted, $fields);
        }

        if (isset($fields['status']) && (string) $fields['status'] === '1') {
            $fields['error'] = isset($fields['error_desc']) && $fields['error_desc'] !== ''
                ? (string) $fields['error_desc'] : 'CCAvenue reported an error.';
            if (isset($fields['error_code']) && $fields['error_code'] !== '') {
                $fields['error'] .= ' (error code '.$fields['error_code'].')';
            }
        } elseif (!isset($fields['order_status'])) {
            $fields['error'] = 'CCAvenue status reply has no order_status.';
        }
        if (array_key_exists('status', $fields)) {
            $fields['ccavenue_status'] = $fields['status'];
            unset($fields['status']);
        }

        return $fields;
    }

    protected function classify($order, $parameters)
    {
        $orderStatus = (string) $order['order_status'];

        if (!isset($order['order_no']) || (string) $order['order_no'] !== (string) $parameters['order_id']) {
            $order['status'] = 'failure';
            $order['error'] = 'The reply is about another order.';
            return $order;
        }

        if ($this->inList($orderStatus, $this->paidStatuses)) {
            if (isset($order['order_amt']) && is_numeric($order['order_amt'])
                && (float) $order['order_amt'] == (float) $parameters['amount']) {
                $order['status'] = 'success';
            } else {
                $order['status'] = 'failure';
                $order['error'] = 'order_amt does not match the expected amount.';
            }
            return $order;
        }

        $order['status'] = $this->inList($orderStatus, $this->failedStatuses) ? 'failure' : 'pending';
        return $order;
    }

    protected function inList($value, $list)
    {
        foreach ($list as $item) {
            if (strcasecmp(trim($value), (string) $item) === 0) {
                return true;
            }
        }
        return false;
    }

    public function getEndPoint()
    {
        return $this->testMode?$this->testEndPoint:$this->liveEndPoint;
    }

    public function request($parameters)
    {
        $this->parameters = array_merge($this->defaultParameters,$parameters);

        $this->checkParameters($this->parameters);

        $this->checkDelimiters($this->parameters);

        $this->merchantData = '';
        foreach($this->parameters as $key=>$value) {
            $this->merchantData .= $key.'='.$value.'&';
        }

        $this->encRequest = $this->encrypt($this->merchantData,$this->workingKey);

        return $this;

    }

    /**
     * @return mixed
     */
    public function send()
    {

        Log::info('Indipay Payment Request Initiated: ');
        return View::make('indipay::ccavenue')->with('encRequest',$this->encRequest)
                             ->with('accessCode',$this->accessCode)
                             ->with('endPoint',$this->getEndPoint());

    }


    /**
     * Check Response
     * @param $request
     * @return array|string 'Decryption Error' if encResp is missing, malformed or cannot be decrypted
     */
    public function response($request)
    {
        $encResponse = $request->encResp;

        if (!is_string($encResponse) || $encResponse === '' || strlen($encResponse) % 2 !== 0 || !ctype_xdigit($encResponse)) {
            return 'Decryption Error';
        }

        $rcvdString = $this->decrypt($encResponse,$this->workingKey);
        if ($rcvdString === false) {
            return 'Decryption Error';
        }
        $this->checkDuplicateKeys($rcvdString);
        parse_str($rcvdString, $decResponse);

        return $decResponse;
    }


    /**
     * The merchant data is a raw key=value&key=value string, so a '&' or '='
     * inside a key, or a '&' inside a value, would inject extra fields. A '='
     * inside a value is harmless (e.g. a redirect_url with a query string).
     * Reject rather than encode, as CCAvenue is not known to decode
     * urlencoded values.
     * @param $parameters
     * @throws IndipayParametersMissingException
     */
    protected function checkDelimiters($parameters)
    {
        foreach ($parameters as $key => $value) {
            if (strpbrk((string) $key, '&=') !== false || strpos((string) $value, '&') !== false) {
                throw new IndipayParametersMissingException("Parameter '$key' must not contain '&' (or '=' in its name).");
            }
        }
    }

    /**
     * parse_str() keeps the last duplicate, so a repeated key in a response
     * could override a field such as order_status. Treat it as tampering.
     * @param $rcvdString
     * @throws IndipayParametersMissingException
     */
    protected function checkDuplicateKeys($rcvdString)
    {
        $seen = array();
        foreach (explode('&', (string) $rcvdString) as $pair) {
            // Normalise the name the way parse_str() will (url-decoding, '.' -> '_').
            parse_str($pair, $parsed);
            $key = key($parsed);
            if ($key === null) {
                continue;
            }
            if (isset($seen[$key])) {
                throw new IndipayParametersMissingException("Duplicate field '$key' in gateway response.");
            }
            $seen[$key] = true;
        }
    }

    /**
     * @param $parameters
     * @throws IndipayParametersMissingException
     */
    public function checkParameters($parameters)
    {
        $validator = Validator::make($parameters, [
            'merchant_id' => 'required',
            'currency' => 'required',
            'redirect_url' => 'required|url',
            'cancel_url' => 'required|url',
            'language' => 'required',
            'order_id' => 'required',
            'amount' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            throw new IndipayParametersMissingException($validator->errors());
        }

    }
    
     /**
     * CCAvenue encryption
     * @param $plainText string
     * @param $key string
     * @return string
     */
    public function encrypt($plainText, $key)
    {
        $key = $this->hextobin(md5($key));
        $initVector = pack("C*", 0x00, 0x01, 0x02, 0x03, 0x04, 0x05, 0x06, 0x07, 0x08, 0x09, 0x0a, 0x0b, 0x0c, 0x0d, 0x0e, 0x0f);
        $openMode = openssl_encrypt($plainText, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $initVector);
        $encryptedText = bin2hex($openMode);
        return $encryptedText;
    }
    

    /**
     * CCAvenue decryption
     * @param $encryptedText string
     * @param $key
     * @return string
     */
    public function decrypt($encryptedText, $key)
    {
        $key = $this->hextobin(md5($key));
        $initVector = pack("C*", 0x00, 0x01, 0x02, 0x03, 0x04, 0x05, 0x06, 0x07, 0x08, 0x09, 0x0a, 0x0b, 0x0c, 0x0d, 0x0e, 0x0f);
        $encryptedText = hex2bin($encryptedText);
        $decryptedText = openssl_decrypt($encryptedText, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $initVector);
        return $decryptedText;
    }

    /**
     * @param $hexString
     * @return string
     */
    protected function hextobin($hexString)
    {
        $length = strlen($hexString);
        $binString="";
        $count=0;
        while($count<$length)
        {
            $subString =substr($hexString,$count,2);
            $packedString = pack("H*",$subString);
            if ($count==0)
            {
                $binString=$packedString;
            }

            else
            {
                $binString.=$packedString;
            }

            $count+=2;
        }
        return $binString;
    }




}
