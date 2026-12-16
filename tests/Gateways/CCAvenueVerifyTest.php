<?php

namespace Softon\Indipay\Tests\Gateways;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Softon\Indipay\Gateways\CCAvenueGateway;
use Softon\Indipay\Gateways\VerifiesPayments;
use Softon\Indipay\Tests\TestCase;

/**
 * verify() against CCAvenue's Order Status Tracker API, faked with a Guzzle MockHandler.
 */
class CCAvenueVerifyTest extends TestCase
{
    private $history;

    private function gatewayAnswering(array $responses)
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CCAvenueGateway(new Client(['handler' => $stack]));
    }

    private function encrypted($plain)
    {
        return (new CCAvenueGateway())->encrypt($plain, 'CCA_WORKING_KEY');
    }

    /** A form-encoded envelope around a JSON body wrapped in Order_Status_Result. */
    private function reply(array $order, $wrap = true)
    {
        $body = json_encode($wrap ? ['Order_Status_Result' => $order] : $order);

        return new Response(200, [], 'status=0&enc_response='.$this->encrypted($body));
    }

    private function order(array $overrides = [])
    {
        return array_merge([
            'status' => 0,
            'order_no' => 'ORD-1',
            'reference_no' => '112233445566',
            'order_status' => 'Successful',
            'order_amt' => 1000.0,
            'order_gross_amt' => 1023.6,
            'order_bank_ref_no' => 'BANK1',
        ], $overrides);
    }

    private function sentForm()
    {
        parse_str((string) $this->history[0]['request']->getBody(), $form);

        return $form;
    }

    public function test_ccavenue_supports_verify()
    {
        $this->assertInstanceOf(VerifiesPayments::class, new CCAvenueGateway());
    }

    public function test_it_posts_an_encrypted_order_status_query_to_the_test_api()
    {
        $gateway = $this->gatewayAnswering([$this->reply($this->order())]);

        $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://apitest.ccavenue.com/apis/servlet/DoWebTrans', (string) $request->getUri());

        $form = $this->sentForm();
        $this->assertSame('CCA_ACCESS', $form['access_code']);
        $this->assertSame('orderStatusTracker', $form['command']);
        $this->assertSame('JSON', $form['request_type']);
        $this->assertSame('JSON', $form['response_type']);
        $this->assertSame('1.1', $form['version']);
        $this->assertSame(
            ['order_no' => 'ORD-1'],
            json_decode((new CCAvenueGateway())->decrypt($form['enc_request'], 'CCA_WORKING_KEY'), true)
        );
    }

    public function test_it_uses_the_live_api_outside_test_mode()
    {
        Config::set('indipay.testMode', false);
        $gateway = $this->gatewayAnswering([$this->reply($this->order())]);

        $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('https://api.ccavenue.com/apis/servlet/DoWebTrans', (string) $this->history[0]['request']->getUri());
    }

    public function test_endpoints_and_version_come_from_config()
    {
        Config::set('indipay.ccavenue.statusTestEndPoint', 'https://example.test/status');
        Config::set('indipay.ccavenue.statusApiVersion', '1.2');
        $gateway = $this->gatewayAnswering([$this->reply($this->order())]);

        $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('https://example.test/status', (string) $this->history[0]['request']->getUri());
        $this->assertSame('1.2', $this->sentForm()['version']);
    }

    public function test_a_published_config_without_the_status_keys_uses_the_defaults()
    {
        Config::set('indipay.ccavenue', [
            'merchantId' => 'CCA_MERCHANT',
            'accessCode' => 'CCA_ACCESS',
            'workingKey' => 'CCA_WORKING_KEY',
            'redirectUrl' => 'indipay/response',
            'cancelUrl' => 'indipay/response',
            'currency' => 'INR',
            'language' => 'EN',
        ]);
        $gateway = $this->gatewayAnswering([$this->reply($this->order(['order_status' => 'Shipped']))]);

        $result = $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('https://apitest.ccavenue.com/apis/servlet/DoWebTrans', (string) $this->history[0]['request']->getUri());
        $this->assertSame('1.1', $this->sentForm()['version']);
        $this->assertSame('success', $result['status']);
    }

    public function test_it_sends_the_tracking_id_as_reference_no_when_given()
    {
        $gateway = $this->gatewayAnswering([$this->reply($this->order())]);

        $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000', 'tracking_id' => '112233445566']);

        $this->assertSame(
            ['order_no' => 'ORD-1', 'reference_no' => '112233445566'],
            json_decode((new CCAvenueGateway())->decrypt($this->sentForm()['enc_request'], 'CCA_WORKING_KEY'), true)
        );
    }

    public static function missingParameters()
    {
        return [
            'no order_id' => [['amount' => '1000']],
            'empty order_id' => [['order_id' => '', 'amount' => '1000']],
            'no amount' => [['order_id' => 'ORD-1']],
            'non-numeric amount' => [['order_id' => 'ORD-1', 'amount' => 'abc']],
        ];
    }

    #[DataProvider('missingParameters')]
    public function test_it_returns_false_and_makes_no_call_without_order_id_and_amount($parameters)
    {
        $gateway = $this->gatewayAnswering([]);

        $this->assertFalse($gateway->verify($parameters));
        $this->assertCount(0, $this->history);
    }

    public function test_a_paid_order_with_the_expected_amount_is_success()
    {
        $result = $this->gatewayAnswering([$this->reply($this->order())])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000.00']);

        $this->assertSame('success', $result['status']);
        $this->assertSame('Successful', $result['order_status']);
        $this->assertSame('112233445566', $result['reference_no']);
        $this->assertSame(1023.6, $result['order_gross_amt']);
        $this->assertSame(0, $result['ccavenue_status']);
    }

    public static function replyShapes()
    {
        return [
            'form envelope, wrapped JSON' => [function ($enc) { return 'status=0&enc_response='.$enc; }, true],
            'form envelope, flat JSON' => [function ($enc) { return 'status=0&enc_response='.$enc; }, false],
            'JSON envelope' => [function ($enc) { return json_encode(['status' => '0', 'enc_response' => $enc]); }, true],
            'JSON envelope, encResponse key' => [function ($enc) { return json_encode(['status' => 0, 'encResponse' => $enc]); }, true],
            'trailing CRLF and spaces' => [function ($enc) { return "status=0&enc_response=".$enc."\r\n  "; }, true],
            'line breaks inside enc_response' => [function ($enc) { return 'status=0&enc_response='.chunk_split($enc, 32, "\r\n"); }, true],
        ];
    }

    #[DataProvider('replyShapes')]
    public function test_it_reads_each_reply_shape($envelope, $wrap)
    {
        $body = json_encode($wrap ? ['Order_Status_Result' => $this->order()] : $this->order());
        $gateway = $this->gatewayAnswering([new Response(200, [], $envelope($this->encrypted($body)))]);

        $result = $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('success', $result['status']);
        $this->assertSame('ORD-1', $result['order_no']);
    }

    public function test_it_reads_an_older_key_value_body()
    {
        $plain = 'order_no=ORD-1&order_status=Successful&order_amt=1000.00&reference_no=112233445566';
        $gateway = $this->gatewayAnswering([new Response(200, [], 'status=0&enc_response='.$this->encrypted($plain))]);

        $result = $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('success', $result['status']);
        $this->assertSame('1000.00', $result['order_amt']);
    }

    public function test_a_key_value_body_with_a_duplicate_field_is_pending()
    {
        $plain = 'order_no=ORD-1&order_status=Aborted&order_status=Successful&order_amt=1000';
        $gateway = $this->gatewayAnswering([new Response(200, [], 'status=0&enc_response='.$this->encrypted($plain))]);

        $result = $gateway->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('pending', $result['status']);
        $this->assertArrayHasKey('error', $result);
    }

    public static function orderStatuses()
    {
        return [
            // Values from the API Implementation Guide in the CCAvenue dashboard.
            'Successful' => ['Successful', 'success'],
            'Shipped' => ['Shipped', 'success'],
            'case-insensitive' => ['SUCCESSFUL', 'success'],
            'Aborted' => ['Aborted', 'failure'],
            'Unsuccessful' => ['Unsuccessful', 'failure'],
            'Invalid' => ['Invalid', 'failure'],
            'Cancelled' => ['Cancelled', 'failure'],
            'Fraud' => ['Fraud', 'failure'],
            'Refunded' => ['Refunded', 'failure'],
            'Auto-Reversed' => ['Auto-Reversed', 'failure'],
            'Initiated' => ['Initiated', 'pending'],
            'Awaited' => ['Awaited', 'pending'],
            'Chargeback' => ['Chargeback', 'failure'],
            'System refund' => ['System refund', 'failure'],
            'Auto-Cancelled' => ['Auto-Cancelled', 'failure'],
            // Redirect-callback values, not documented for the status API: never trusted as paid or failed.
            'Success (redirect vocabulary)' => ['Success', 'pending'],
            'Failure (redirect vocabulary)' => ['Failure', 'pending'],
            'Timeout' => ['Timeout', 'pending'],
            'an unknown value' => ['Something New', 'pending'],
            'empty' => ['', 'pending'],
        ];
    }

    #[DataProvider('orderStatuses')]
    public function test_order_status_maps_to_success_failure_or_pending($orderStatus, $expected)
    {
        $result = $this->gatewayAnswering([$this->reply($this->order(['order_status' => $orderStatus]))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame($expected, $result['status']);
    }

    public function test_paid_and_failed_statuses_come_from_config()
    {
        Config::set('indipay.ccavenue.paidStatuses', ['Captured']);
        Config::set('indipay.ccavenue.failedStatuses', ['Declined']);

        $this->assertSame('success', $this->gatewayAnswering([$this->reply($this->order(['order_status' => 'Captured']))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000'])['status']);
        $this->assertSame('pending', $this->gatewayAnswering([$this->reply($this->order(['order_status' => 'Successful']))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000'])['status']);
        $this->assertSame('failure', $this->gatewayAnswering([$this->reply($this->order(['order_status' => 'Declined']))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000'])['status']);
    }

    public function test_a_paid_order_with_another_amount_is_failure()
    {
        $result = $this->gatewayAnswering([$this->reply($this->order(['order_amt' => 10.0]))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('failure', $result['status']);
        $this->assertSame('order_amt does not match the expected amount.', $result['error']);
    }

    public function test_the_amount_check_uses_order_amt_not_the_gross_amount()
    {
        // With surcharge on, the gross amount includes the customer's charges; order_amt is the order's own amount.
        $result = $this->gatewayAnswering([$this->reply($this->order(['order_amt' => 1000.0, 'order_gross_amt' => 1023.6]))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1023.6']);

        $this->assertSame('failure', $result['status']);
    }

    public function test_a_paid_order_without_order_amt_is_failure()
    {
        $order = $this->order();
        unset($order['order_amt']);

        $result = $this->gatewayAnswering([$this->reply($order)])->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('failure', $result['status']);
    }

    public function test_a_reply_about_another_order_is_failure()
    {
        $result = $this->gatewayAnswering([$this->reply($this->order(['order_no' => 'ORD-2']))])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('failure', $result['status']);
        $this->assertSame('The reply is about another order.', $result['error']);
    }

    public function test_an_api_error_in_the_envelope_is_pending()
    {
        // Reply observed from api.ccavenue.com for an access code not enabled for API calls.
        $result = $this->gatewayAnswering([new Response(200, [], "status=1&enc_response=Access_code: Invalid Parameter\n&enc_error_code=51407")])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('pending', $result['status']);
        $this->assertSame('Access_code: Invalid Parameter (error code 51407)', $result['error']);
    }

    public function test_an_error_inside_the_decrypted_reply_is_pending()
    {
        $result = $this->gatewayAnswering([$this->reply([
            'status' => 1, 'error_desc' => 'No records found', 'error_code' => '51313',
        ])])->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('pending', $result['status']);
        $this->assertSame('No records found (error code 51313)', $result['error']);
        $this->assertSame(1, $result['ccavenue_status']);
    }

    public function test_a_reply_without_order_status_is_pending()
    {
        $result = $this->gatewayAnswering([$this->reply(['status' => 0, 'order_no' => 'ORD-1'])])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('pending', $result['status']);
    }

    public static function unreadableReplies()
    {
        return [
            'HTTP 500' => [new Response(500, [], 'oops')],
            'no enc_response' => [new Response(200, [], 'status=0')],
            'not hex' => [new Response(200, [], 'status=0&enc_response=zzzz')],
            'odd length' => [new Response(200, [], 'status=0&enc_response=abc')],
            'not a whole block' => [new Response(200, [], 'status=0&enc_response=aabbcc')],
            'empty body' => [new Response(200, [], '')],
        ];
    }

    #[DataProvider('unreadableReplies')]
    public function test_an_unreadable_reply_is_pending($response)
    {
        $result = $this->gatewayAnswering([$response])->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('pending', $result['status']);
        $this->assertArrayHasKey('error', $result);
    }

    public function test_a_reply_encrypted_with_another_key_is_pending()
    {
        $other = (new CCAvenueGateway())->encrypt(json_encode($this->order()), 'some-other-key');
        $result = $this->gatewayAnswering([new Response(200, [], 'status=0&enc_response='.$other)])
            ->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame('pending', $result['status']);
    }

    public function test_a_transport_error_is_pending()
    {
        $result = $this->gatewayAnswering([
            new ConnectException('Connection refused', new Psr7Request('POST', 'https://apitest.ccavenue.com/apis/servlet/DoWebTrans')),
        ])->verify(['order_id' => 'ORD-1', 'amount' => '1000']);

        $this->assertSame(['status' => 'pending', 'error' => 'CCAvenue status call failed.'], $result);
    }
}
