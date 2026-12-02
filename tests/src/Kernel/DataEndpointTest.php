<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\Controller\PartNumberController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the shape of the JSON the data endpoint returns.
 */
#[CoversClass(PartNumberController::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class DataEndpointTest extends CustomerPartNumberKernelTestBase {

  /**
   * Tests that both maps stay JSON objects, whatever their keys look like.
   *
   * PHP turns the keys "0", "1" into a list, which json_encode() writes as
   * an array; clients are promised objects keyed by what they asked for.
   */
  public function testMapsAreObjects(): void {
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, $this->createVariation('W-100'), '0');
    $this->createPartNumber($acme, $this->createVariation('W-200'), '1');
    $this->setCurrentUser($acme);

    $controller = PartNumberController::create($this->container);
    $request = Request::create('/part-numbers/data', 'GET', ['part_number' => ['0', '1']]);
    $data = json_decode((string) $controller->data($request)->getContent());
    $this->assertInstanceOf(\stdClass::class, $data->part_numbers);
    $this->assertSame(['0', '1'], array_map('strval', array_keys(get_object_vars($data->part_numbers))));
    $this->assertSame('W-100', $data->part_numbers->{'0'}->sku);
  }

}
