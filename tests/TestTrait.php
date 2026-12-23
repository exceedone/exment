<?php

namespace Exceedone\Exment\Tests;

use Exceedone\Exment\Database\Eloquent\ExtendedBuilder;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\CustomTable;
use DMS\PHPUnitExtensions\ArraySubset\ArraySubsetAsserts;

// cannot call PHPUnit\Framework\Constraint\ArraySubset.
// use ArrayAccess;
// use PHPUnit\Framework\InvalidArgumentException;
// use PHPUnit\Framework\Constraint\ArraySubset;

trait TestTrait
{
    /**
     * Called by Laravel for every test that uses this trait. exment:update does not run composer
     * on the site of the tests, whatever the environment a test sets. SiteUpgradeTest turns it on
     * for a folder and a runner of its own.
     */
    protected function setUpTestTrait(): void
    {
        config(['exment.update_runs_composer' => false]);
    }

    // use ArraySubsetAsserts;

    /**
     * Assert that the response is a superset of the given JSON.
     *
     * @param  array<mixed>  $subset
     * @param  array<mixed>  $array
     * @param  string  $message
     * @param  bool  $strict
     * @return void
     */
    public function assertArraySubset(array $subset, array $array, string $message = '', bool $strict = false): void
    {
        foreach ($subset as $key => $value) {
            $this->assertArrayHasKey($key, $array, $message ?: "Failed asserting that array has key '$key'");

            if (is_array($value) && is_array($array[$key])) {
                $this->assertArraySubset($value, $array[$key], $message, $strict);
            } else {
                $strict
                    ? $this->assertSame($value, $array[$key], $message ?: "Failed asserting that values for key '$key' are identical")
                    : $this->assertEquals($value, $array[$key], $message ?: "Failed asserting that values for key '$key' are equal");
            }
        }
    }

    /**
     * @param  mixed $value1
     * @param mixed $value2
     * @return $this
     */
    protected function assertMatch($value1, $value2)
    {
        return $this->_assertMatch($value1, $value2, true);
    }


    /**
     * @param string $pattern
     * @param string $string
     * @param string $message
     * @return void
     */
    protected function assertMatchRegex(string $pattern, string $string, string $message = ''): void
    {
        $this->assertMatchesRegularExpression($pattern, $string, $message);
    }

    /**
     * @param mixed $value1
     * @param mixed $value2
     * @return $this
     */
    protected function assertNotMatch($value1, $value2)
    {
        return $this->_assertMatch($value1, $value2, false);
    }

    /**
     * @param mixed  $value1
     * @param mixed  $value2
     * @param bool $isTrue
     * @return $this
     */
    protected function _assertMatch($value1, $value2, bool $isTrue)
    {
        $messageV1 = is_array($value1) ? json_encode($value1) : $value1;
        $messageV2 = is_array($value2) ? json_encode($value2) : $value2;

        $result = isMatchString($messageV1, $messageV2);
        $this->assertTrue($result === $isTrue, "value1 is $messageV1, but value2 is $messageV2. Expect result is " . ($isTrue ? 'match' : 'not match') . '.');

        return $this;
    }

    /**
     * Get the body of a file download response.
     *
     * FileController::responseStream() never builds the body as a string: a local file is sent
     * as a BinaryFileResponse and any other disk as a streamed response, because reading a whole
     * file into memory is what breaks the memory_limit of php.ini on a large file.
     *
     * getContent() returns false for both of those responses, so the body has to be read from
     * the file itself or captured while the response writes it out.
     *
     * @param mixed $response
     * @return string
     */
    protected function getDownloadedContent($response)
    {
        $baseResponse = $response->baseResponse ?? $response;

        if ($baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return (string)file_get_contents($baseResponse->getFile()->getPathname());
        }

        if ($baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            ob_start();
            $baseResponse->sendContent();
            return (string)ob_get_clean();
        }

        return (string)$baseResponse->getContent();
    }


    /**
     * Check post's Response
     *
     * @param mixed $response
     * @param string|null $expectUrl
     * @return void
     */
    protected function assertPostResponse($response, ?string $expectUrl)
    {
        $statusCode = $response->getStatusCode();
        $this->assertTrue(in_array($statusCode, [200, 302]), "Status code is {$statusCode}.");

        if ($statusCode == 302) {
            $this->assertMatch($response->getTargetUrl(), $expectUrl);
        }
    }

    /**
     * Skip test temporarily.
     *
     * @param mixed $skipMatch
     * @param string|null $messsage
     * @return void
     * @throws \Exception
     */
    protected function skipTempTestIfTrue($skipMatch, ?string $messsage = null)
    {
        $result = null;
        if ($skipMatch instanceof \Closure) {
            $result = $skipMatch();
        } elseif (is_bool($skipMatch)) {
            $result = $skipMatch;
        } else {
            throw new \Exception('skipTempTestIfTrue is only bool or Closure');
        }

        if ($result) {
            $this->markTestSkipped('This function is temporarily skipped. ' . $messsage);
        }
    }

    /**
     * Skip test everytime.
     *
     * @param string $messsage showing message why this test is skipped.
     * @return void
     */
    protected function skipTempTest(?string $messsage = null)
    {
        $this->markTestSkipped('This function is temporarily skipped. ' . $messsage);
    }

    /**
     * Initialize all test
     *
     * @return void
     */
    protected function initAllTest()
    {
        System::clearCache();
        \Exceedone\Exment\Middleware\Morph::defineMorphMap();
        \Exceedone\Exment\Middleware\ExmentDebug::handleLog();
        getModelName(SystemTableName::USER);
        getModelName(SystemTableName::ORGANIZATION);
    }


    /**
     * Check custom value's permission after getting api
     *
     * @param CustomTable $custom_table
     * @param array<mixed> $ids
     * @param \Closure|null $filterCallback
     * @return void
     */
    protected function checkCustomValuePermission(CustomTable $custom_table, $ids, ?\Closure $filterCallback = null)
    {
        // get all ids
        /** @phpstan-ignore-next-line */
        $allIds = \DB::table(getDBTableName($custom_table))->select('id')->pluck('id');
        $query = $custom_table->getValueModel()->withoutGlobalScopes();

        if ($filterCallback) {
            $filterCallback($query);
        }
        $all_custom_values = $query->findMany($allIds);

        foreach ($all_custom_values as $all_custom_value) {
            // if find target user ids, check has permisison
            /** @var mixed $all_custom_value */
            $hasPermission = in_array($all_custom_value->id, $ids);
            $hasPermissionString = $hasPermission ? 'true' : 'false';

            $this->assertTrue($hasPermission === $custom_table->hasPermissionData($all_custom_value->id), "id {$all_custom_value->id}'s permission expects {$hasPermissionString}, but wrong.");
        }
    }


    /**
     * @return string
     */
    protected function getTextDirPath(): string
    {
        $dir = storage_path('app/tests');
        /** @phpstan-ignore-next-line */
        \Exment::makeDirectory($dir);

        return $dir;
    }

    /**
     * @param string $fileName
     * @return string
     */
    protected function getTextFilePath($fileName = 'file.txt'): string
    {
        $dir = $this->getTextDirPath();

        // create file
        $file = path_join($dir, $fileName);
        /** @phpstan-ignore-next-line */
        if (!\File::exists($file)) {
            /** @phpstan-ignore-next-line */
            \File::put($file, TestDefine::FILE_BASE64);
        }
        return $file;
    }

    /**
     * @param string $imageName
     * @return mixed|string
     */
    protected function getTextImagePath($imageName = 'image.png')
    {
        $dir = $this->getTextDirPath();
        // create file
        $file = path_join($dir, $imageName);
        /** @phpstan-ignore-next-line */
        if (!\File::exists($file)) {
            // convert to base64. This string is 1*1 rad color's image
            $f = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAAXNSR0IArs4c6QAAAARnQU1BAACxjwv8YQUAAAAJcEhZcwAADsIAAA7CARUoSoAAAAANSURBVBhXY3gro/IfAAVUAi3GPZKdAAAAAElFTkSuQmCC');
            /** @phpstan-ignore-next-line */
            \File::put($file, $f);
        }
        return $file;
    }

    /**
     * @param string $fileName
     * @return mixed
     */
    protected function getTextFileObject($fileName = 'file.txt')
    {
        $file = $this->getTextFilePath($fileName);
        /** @phpstan-ignore-next-line */
        return \File::get($file);
    }

    /**
     * @param string $imageName
     * @return mixed
     */
    protected function getTextImageObject($imageName = 'image.png')
    {
        $file = $this->getTextImagePath($imageName);
        /** @phpstan-ignore-next-line */
        return \File::get($file);
    }


    /**
     * @param mixed $obj
     * @param mixed $methodName
     * @param mixed[] $args
     * @return mixed
     * @throws \ReflectionException
     */
    protected function callProtectedMethod($obj, $methodName, ...$args)
    {
        // @phpstan-ignore-next-line
        $method = new \ReflectionMethod(get_class($obj), $methodName);
        $method->setAccessible(true);
        return $method->invoke($obj, ...$args);
    }

    /**
     * @param mixed $className
     * @param mixed $methodName
     * @param mixed[] $args
     * @return mixed
     * @throws \ReflectionException
     */
    protected function callStaticProtectedMethod($className, $methodName, ...$args)
    {
        $method = new \ReflectionMethod($className, $methodName);
        $method->setAccessible(true);
        return $method->invokeArgs(null, $args);
    }

    // /**
    //  * Asserts that an array has a specified subset.
    //  * (Moved method because it was removed in PHPUnit9)
    //  *
    //  * @param array|ArrayAccess|mixed[] $subset
    //  * @param array|ArrayAccess|mixed[] $array
    //  *
    //  * @throws ExpectationFailedException
    //  * @throws InvalidArgumentException
    //  * @throws Exception
    //  */
    // public static function assertArraySubsetExm($subset, $array, bool $checkForObjectIdentity = false, string $message = ''): void
    // {
    //     if (!(is_array($subset) || $subset instanceof ArrayAccess)) {
    //         throw InvalidArgumentException::create(
    //             1,
    //             'array or ArrayAccess'
    //         );
    //     }

    //     if (!(is_array($array) || $array instanceof ArrayAccess)) {
    //         throw InvalidArgumentException::create(
    //             2,
    //             'array or ArrayAccess'
    //         );
    //     }

    //     $constraint = new ArraySubset($subset, $checkForObjectIdentity);

    //     static::assertThat($array, $constraint, $message);
    // }

    /**
     * Assert that the expected error array is a subset of the actual validation messages.
     *
     * @param array<mixed> $errors expected errors, e.g. ['field' => ['message']]
     * @param array<mixed> $messages actual messages from validator->getMessages()
     * @return void
     */
    protected function assertJsonExment(array $errors, array $messages): void
    {
        $this->assertArraySubset($errors, $messages);
    }
}
