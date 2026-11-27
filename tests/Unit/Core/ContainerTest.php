<?php
/**
 * Container tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Core;

use SmartPaymentRecovery\Core\Container;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers sharing, unknown ids and cycle detection.
 */
class ContainerTest extends TestCase {

	/**
	 * Factories run once.
	 */
	public function test_get_returns_same_instance() {
		$calls     = 0;
		$container = new Container();
		$container->set(
			'a',
			function () use ( &$calls ) {
				++$calls;
				return new \stdClass();
			}
		);

		$this->assertTrue( $container->has( 'a' ) );
		$this->assertSame( $container->get( 'a' ), $container->get( 'a' ) );
		$this->assertSame( 1, $calls );
	}

	/**
	 * Factories receive the container.
	 */
	public function test_factory_can_resolve_dependencies() {
		$container = new Container();
		$container->set(
			'dep',
			function () {
				return new \stdClass();
			}
		);
		$container->set(
			'svc',
			function ( Container $c ) {
				$o      = new \stdClass();
				$o->dep = $c->get( 'dep' );
				return $o;
			}
		);

		$this->assertSame( $container->get( 'dep' ), $container->get( 'svc' )->dep );
	}

	/**
	 * Unknown ids throw and name the id.
	 */
	public function test_unknown_id_throws() {
		$container = new Container();

		$this->assertFalse( $container->has( 'nope' ) );
		$this->expectException( \OutOfBoundsException::class );
		$this->expectExceptionMessage( 'nope' );
		$container->get( 'nope' );
	}

	/**
	 * A service requesting itself throws.
	 */
	public function test_circular_dependency_throws() {
		$container = new Container();
		$container->set(
			'a',
			function ( Container $c ) {
				return $c->get( 'a' );
			}
		);

		$this->expectException( \LogicException::class );
		$container->get( 'a' );
	}

	/**
	 * A to B to A throws, and the container stays usable afterwards.
	 */
	public function test_indirect_circular_dependency_throws() {
		$container = new Container();
		$container->set(
			'a',
			function ( Container $c ) {
				return $c->get( 'b' );
			}
		);
		$container->set(
			'b',
			function ( Container $c ) {
				return $c->get( 'a' );
			}
		);
		$container->set(
			'ok',
			function () {
				return new \stdClass();
			}
		);

		try {
			$container->get( 'a' );
			$this->fail( 'Expected LogicException.' );
		} catch ( \LogicException $e ) {
			$this->assertInstanceOf( \stdClass::class, $container->get( 'ok' ) );
		}
	}
}
