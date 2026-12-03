<?php

/**
 * Shipping provider integrations (e.g. DHL, DPD, GLS, Hermes - incl. the versions bundled with older Germanized Pro
 * versions) extend core classes and are updated independently: changing the signature of an overridden method
 * leads to a fatal error (incompatible declaration) as soon as the integration's class is loaded.
 */
class BackwardsCompatibility extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	/**
	 * Methods overridden by released integrations: class => method => number of parameters.
	 */
	public function test_signatures_of_overridden_methods() {
		$signatures = array(
			\Vendidero\Shiptastic\Labels\Label::class => array(
				'get_filename'      => 1, // DHL\Label\DHL::get_filename( $file_type = '' )
				'get_new_filename'  => 1,
				'upload_label_file' => 2,
			),
		);

		foreach ( $signatures as $class => $methods ) {
			foreach ( $methods as $method => $count ) {
				$reflection = new ReflectionMethod( $class, $method );

				$this->assertEquals( $count, $reflection->getNumberOfParameters(), "{$class}::{$method}() must keep its signature, pass additional arguments via func_get_arg()." );
			}
		}
	}

	/**
	 * An override with the original signature (e.g. DHL <= 4.2.3) does not pass the file format to the parent.
	 */
	public function test_label_override_with_original_signature() {
		$label = new class() extends \Vendidero\Shiptastic\Labels\Label {
			public function get_filename( $file_type = '' ) {
				return parent::get_filename( $file_type );
			}
		};

		$label->set_shipping_provider( 'test' );
		$label->set_shipment_id( 4711 );

		$this->assertEquals( 'test-4711.pdf', $label->get_filename() );

		$path = $label->upload_label_file( '^XA^FO50,50^FDTest^FS^XZ', '', 'zpl' );

		$this->assertStringEndsWith( 'test-4711.zpl', $path );
		$this->assertEquals( 'zpl', $label->get_file_format() );

		wp_delete_file( $label->get_file() );
	}
}
