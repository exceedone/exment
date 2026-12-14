<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Model\ApiClient;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Tests\TestTrait;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Routing\Middleware\ThrottleRequests;

abstract class ApiTestBase extends FeatureTestBase
{
    use TestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        // The API tests call the API many times as the same user: the "api" rate limit (60 per minute)
        // would refuse them with 429. ApiThrottleTest tests the rate limit.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /**
     * Get Client Id and Secret
     *
     * @return array<mixed> [client_id, client_secret]
     */
    protected function getClientIdAndSecret()
    {
        // get client id and secret token
        $client = ApiClient::withoutGlobalScope('only_self')->where('name', Define::API_FEATURE_TEST)->first();

        // the secret is stored hashed (Passport 13): use the seeded plain value
        return [$client->id, Define::API_FEATURE_TEST_SECRET];
    }

    /**
     * Get Client Id and Secret and Key
     *
     * @return array<mixed> [client_id, client_secret, api_key]
     */
    protected function getClientIdAndSecretAndKey()
    {
        // get client id and secret token
        $client = ApiClient::withoutGlobalScope('only_self')->where('name', Define::API_FEATURE_TEST_APIKEY)->first();

        return [$client->id, Define::API_FEATURE_TEST_SECRET, $client->client_api_key->key];
    }

    /**
     * @param string $user_code
     * @param string $password
     * @param array<mixed> $scope
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function getPasswordToken($user_code, $password, $scope = [])
    {
        $this->initAllTest();
        list($client_id, $client_secret) = $this->getClientIdAndSecret();

        if (\is_nullorempty($scope)) {
            $scope = ApiScope::arrays();
        }

        return $this->post(exment_api_urls('oauth', 'token'), [
            "grant_type" => "password",
            "client_id" => $client_id,
            "client_secret" =>  $client_secret,
            "username" =>  $user_code,
            "password" =>  $password,
            "scope" =>  implode(' ', $scope),
        ]);
    }

    /**
     * Get API Key
     * @param array<mixed> $scope
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function getApiKey($scope = [])
    {
        $this->initAllTest();
        list($client_id, $client_secret, $api_key) = $this->getClientIdAndSecretAndKey();

        if (\is_nullorempty($scope)) {
            $scope = ApiScope::arrays();
        }

        return $this->post(exment_api_urls('oauth', 'token'), [
            "grant_type" => "api_key",
            "client_id" => $client_id,
            "client_secret" =>  $client_secret,
            "api_key" =>  $api_key,
            "scope" =>  implode(' ', $scope),
        ]);
    }


    /**
     * Get Admin access token for administrator
     * @param array<mixed> $scope
     * @return string
     */
    protected function getAdminAccessToken($scope = [])
    {
        $response = $this->getPasswordToken('admin', 'adminadmin', $scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get Admin access token for administrator. get as api key
     * @param array<mixed> $scope
     * @return string
     */
    protected function getAdminAccessTokenAsApiKey($scope = [])
    {
        $response = $this->getApiKey($scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get user1 access token for all-edit user
     * @param array<mixed> $scope
     * @return string
     */
    protected function getUser1AccessToken($scope = [])
    {
        $response = $this->getPasswordToken('user1', 'user1user1', $scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get user2 access token for general user
     * @param array<mixed> $scope
     * @return string
     */
    protected function getUser2AccessToken($scope = [])
    {
        $response = $this->getPasswordToken('user2', 'user2user2', $scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get dev0-userB access token for general user
     * @param array<mixed> $scope
     * @return string
     */
    protected function getDevUserBAccessToken($scope = [])
    {
        $response = $this->getPasswordToken('dev0-userB', 'dev0-userB', $scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get dev1-userC access token for general user
     * @param array<mixed> $scope
     * @return string
     */
    protected function getDev1UserCAccessToken($scope = [])
    {
        $response = $this->getPasswordToken('dev1-userC', 'dev1-userC', $scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get user access token for target user
     * @param mixed $userid
     * @param string $password
     * @param array<mixed> $scope
     * @return string
     */
    protected function getUserAccessToken($userid, $password, $scope = [])
    {
        $response = $this->getPasswordToken($userid, $password, $scope);

        // @phpstan-ignore-next-line
        return array_get(json_decode_ex($response->baseResponse->getContent(), true), 'access_token');
    }

    /**
     * Get public form uri
     * @param mixed $userid
     * @return string
     */
    protected function getPublicFormApiUri($userid)
    {
        $custom_table = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST);
        $custom_form = CustomForm::getDefault($custom_table);
        $public_form = PublicForm::where('custom_form_id', $custom_form->id)->first();

        return $public_form->getApiUrl();
    }




    /**
     * Json inner fragment
     * @param mixed $response
     * @param array<mixed> $arrays
     * @return void
     */
    protected function assertJsonTrue($response, $arrays)
    {
        $json = json_decode_ex($response->baseResponse->getContent(), true);
        $this->assertJsonTrueFunc([], $arrays, $json);
    }

    /**
     * @param mixed $keys
     * @param array<mixed> $arrays
     * @param mixed $json
     * @return void
     */
    protected function assertJsonTrueFunc($keys, $arrays, $json)
    {
        foreach ($arrays as $k => $v) {
            $copykeys = $keys;
            $copykeys[] = $k;
            if (is_array($v)) {
                $this->assertJsonTrueFunc($copykeys, $v, $json);
            } else {
                $checkKey = implode('.', $copykeys);
                $checkValue = array_get($json, $checkKey);
                $jsonString = json_encode($json);
                $this->assertTrue($checkValue == $v, "key $checkKey is $checkValue, but value is $v".PHP_EOL.PHP_EOL.$jsonString);
            }
        }
    }
}
