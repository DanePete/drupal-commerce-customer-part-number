<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\Access\SelfServiceAccessCheck;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests every route against every kind of user.
 */
#[CoversClass(SelfServiceAccessCheck::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class RouteAccessTest extends CustomerPartNumberBrowserTestBase {

  /**
   * Tests the access matrix.
   */
  public function testAccessMatrix(): void {
    $this->createProduct('Widget', ['W-100']);
    $manager = $this->createCustomer();
    $viewer = $this->createCustomer(['view own commerce_customer_part_number', 'view commerce_product']);
    $other = $this->createCustomer();
    $outsider = $this->createCustomer(['view commerce_product']);
    $mine = $this->createPartNumber($manager, 'W-100', 'AB-100');
    $theirs = $this->createPartNumber($other, 'W-100', 'NW-100');
    $token = str_repeat('a', 32);

    $m = ['user' => $manager->id()];
    $mine_params = $m + ['commerce_customer_part_number' => $mine->id()];
    // Another customer's part number, reached through the manager's URL.
    $tampered = $m + ['commerce_customer_part_number' => $theirs->id()];
    $routes = [
      // Route => [route parameters, expected codes keyed by user label].
      'entity.commerce_customer_part_number.collection' => [
        [],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 403,
          'manager' => 403,
          'admin' => 200,
        ],
      ],
      'entity.commerce_customer_part_number.add_form' => [
        [],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 403,
          'manager' => 200,
          'admin' => 200,
        ],
      ],
      'entity.commerce_customer_part_number.edit_form' => [
        ['commerce_customer_part_number' => $mine->id()],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'entity.commerce_customer_part_number.delete_form' => [
        ['commerce_customer_part_number' => $mine->id()],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      // Core denies the bulk delete form until something is selected; the
      // selection itself is tested in AdminUiTest.
      'entity.commerce_customer_part_number.delete_multiple_form' => [
        [],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'manager' => 403,
          'admin' => 403,
        ],
      ],
      'commerce_customer_part_number.import' => [
        [],
        [
          'anonymous' => 403,
          'manager' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.export' => [
        [],
        [
          'anonymous' => 403,
          'manager' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.settings' => [
        [],
        [
          'anonymous' => 403,
          'manager' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.user_list' => [
        $m,
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.user_add' => [
        $m,
        [
          'anonymous' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.user_edit' => [
        $mine_params,
        [
          'anonymous' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.user_delete' => [
        $mine_params,
        [
          'anonymous' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.user_import' => [
        $m,
        [
          'anonymous' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.user_export' => [
        $m,
        [
          'anonymous' => 403,
          'manager' => 200,
          'other' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.quick_order' => [
        [],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 200,
          'manager' => 200,
        ],
      ],
      'commerce_customer_part_number.data' => [
        [],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 200,
          'manager' => 200,
        ],
      ],
      'commerce_customer_part_number.autocomplete' => [
        [],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'viewer' => 200,
          'manager' => 200,
        ],
      ],
      'commerce_customer_part_number.admin_import_report' => [
        [],
        [
          'anonymous' => 403,
          'manager' => 403,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.admin_export_ready' => [
        ['token' => $token],
        [
          'anonymous' => 403,
          'manager' => 403,
          'admin' => 404,
        ],
      ],
      'commerce_customer_part_number.import_report' => [
        [],
        [
          'anonymous' => 403,
          'viewer' => 403,
          'manager' => 200,
          'admin' => 200,
        ],
      ],
      'commerce_customer_part_number.import_report_errors' => [
        [],
        [
          'anonymous' => 403,
          'viewer' => 403,
          'manager' => 404,
        ],
      ],
      'commerce_customer_part_number.export_ready' => [
        ['token' => $token],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'manager' => 404,
        ],
      ],
      'commerce_customer_part_number.export_download' => [
        ['token' => $token],
        [
          'anonymous' => 403,
          'outsider' => 403,
          'manager' => 404,
        ],
      ],
    ];
    $users = [
      'anonymous' => NULL,
      'outsider' => $outsider,
      'viewer' => $viewer,
      'manager' => $manager,
      'other' => $other,
      'admin' => $this->adminUser,
    ];
    foreach ($users as $label => $account) {
      $account instanceof UserInterface ? $this->drupalLogin($account) : $this->drupalLogout();
      foreach ($routes as $route => [$parameters, $expected]) {
        if (!isset($expected[$label])) {
          continue;
        }
        $this->drupalGet(Url::fromRoute($route, $parameters));
        $this->assertStatus($expected[$label], $label, $account, $route, $parameters);
      }
    }

    // A part number of another customer cannot be reached through one's own
    // pages, whichever way the URL is built.
    $this->drupalLogin($manager);
    $this->drupalGet(Url::fromRoute('commerce_customer_part_number.user_edit', $tampered));
    $this->assertStatus(403, 'manager (tampered URL)', $manager, 'commerce_customer_part_number.user_edit', $tampered);
    $this->drupalGet(Url::fromRoute('commerce_customer_part_number.user_delete', $tampered));
    $this->assertStatus(403, 'manager (tampered URL)', $manager, 'commerce_customer_part_number.user_delete', $tampered);
    $staff_edit = ['commerce_customer_part_number' => $theirs->id()];
    $this->drupalGet(Url::fromRoute('entity.commerce_customer_part_number.edit_form', $staff_edit));
    $this->assertStatus(403, 'manager (another customer\'s staff edit form)', $manager, 'entity.commerce_customer_part_number.edit_form', $staff_edit);
    // A malformed token never reaches the controller.
    $this->drupalGet('/part-numbers/export/short');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Asserts a response status, explaining a mismatch fully.
   *
   * A 200 where a 403 belongs was once seen in this test and never
   * reproduced. If it comes back, this message holds what is needed to tell
   * a real bypass from a test artifact: who was logged in (and what the
   * session believes), whose part number the URL names and who owns it,
   * what the page said, and which headers came back.
   *
   * @param int $expected
   *   The expected status code.
   * @param string $label
   *   Who is asking, as the test names them.
   * @param \Drupal\user\UserInterface|null $account
   *   The logged-in user, if any.
   * @param string $route
   *   The route name.
   * @param array<string, mixed> $parameters
   *   The route parameters.
   */
  protected function assertStatus(int $expected, string $label, ?UserInterface $account, string $route, array $parameters): void {
    $session = $this->getSession();
    $status = $session->getStatusCode();
    if ($status === $expected) {
      $this->assertSame($expected, $status);
      return;
    }
    $lines = [
      sprintf('%s on %s: expected %d, got %d.', $label, $route, $expected, $status),
      'URL: ' . $session->getCurrentUrl(),
      'Logged-in user (test): ' . ($account ? $account->id() . ' ' . $account->getAccountName() : 'anonymous'),
      'Logged-in user (browser session): ' . ($this->loggedInUser ? $this->loggedInUser->id() : 'none'),
    ];
    $part_number_id = $parameters['commerce_customer_part_number'] ?? NULL;
    if ($part_number_id) {
      $storage = \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number');
      $storage->resetCache([$part_number_id]);
      $part_number = $storage->load($part_number_id);
      assert($part_number === NULL || $part_number instanceof CustomerPartNumberInterface);
      $lines[] = 'Part number ' . $part_number_id . ': ' . ($part_number ? 'owner ' . $part_number->getPartNumberOwner()?->key() : 'does not exist');
    }
    $lines[] = 'Page: ' . mb_substr((string) preg_replace('/\s+/', ' ', $session->getPage()->getText()), 0, 300);
    // Without the deprecation notices the test runner adds as headers.
    $headers = array_filter($session->getResponseHeaders(), static fn (string $name): bool => !str_starts_with($name, 'X-Drupal-Assertion'), ARRAY_FILTER_USE_KEY);
    $lines[] = 'Headers: ' . json_encode($headers);
    $this->fail(implode("\n", $lines));
  }

}
