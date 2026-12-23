<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Dynamic tags in names and messages (%user_login%, %post_title%, %field_…% …): finding and filling them in.
 */
class NameTemplates {

	public static function contains_tags( $type = '', $template = '' ) {
		// Define tags
		$user_tags = [
			'%user_login%',
			'%user_email%',
			'%first_name%',
			'%last_name%',
			'%display_name%',
			'%user_id%',
			'%user_role%',
			'%user_meta_{key}%'
		];

		$post_tags = [
			'%post_id%',
			'%post_title%',
			'%post_slug%',
			'%post_author%',
			'%post_date%',
			'%post_modified%',
			'%post_type%',
			'%post_status%',
			'%post_category%',
			'%post_tags%',
			'%post_meta_{key}%'
		];

		$woocommerce_tags = [
			'%wc_product_name%',
			'%wc_product_id%',
			'%wc_product_sku%',
			'%wc_product_slug%',
			'%wc_product_price%',
			'%wc_product_sale_price%',
			'%wc_product_regular_price%',
			'%wc_product_tags%',
			'%wc_product_type%',
			'%wc_product_status%',
			'%wc_product_meta_{key}%',
		];

		$post_tags = array_merge( $post_tags, $woocommerce_tags );  // Merge post tags and WooCommerce tags

		if ( $type == 'user' ) {
			return array_reduce( $user_tags, function ( $carry, $item ) use ( $template ) {
					return $carry || strpos( $template, $item ) !== false;
				}, false ) || strpos( $template, '%user_meta_' ) !== false;
		} elseif ( $type == 'post' ) {
			return array_reduce( $post_tags, function ( $carry, $item ) use ( $template ) {
					return $carry || strpos( $template, $item ) !== false;
				}, false ) || strpos( $template, '%post_meta_' ) !== false;
		} elseif ( $type == 'woocommerce' ) {
			return array_reduce( $woocommerce_tags, function ( $carry, $item ) use ( $template ) {
				return $carry || strpos( $template, $item ) !== false;
			}, false );
		} elseif ( $type == 'form' ) {
			return (bool) preg_match( '/%(form_title|form_id|entry_id)%/', $template );
		} elseif ( $type == 'field' ) {
			return strpos( $template, '%field_' ) !== false;
		} elseif ( $type == 'field_id' ) {
			return strpos( $template, '%field_id_' ) !== false;
		}

		return false;

	}

	public static function replace_template_tags( $data, $extra_tag_values = [] ) {

		// Order uploads belong to the customer, including guests without a WP user.
		if ( ! empty( $data['wc_order'] ) && empty( $data['user'] ) ) {
			$order = $data['wc_order'];
			$data['user'] = $order->get_user();
			if ( ! $data['user'] ) {
				$data['user'] = (object) [
					'ID'           => $order->get_order_key(),
					'user_login'   => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'display_name' => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'first_name'   => $order->get_billing_first_name(),
					'last_name'    => $order->get_billing_last_name(),
					'user_email'   => $order->get_billing_email(),
					'roles'        => [],
				];
			}
		}

		$name_template = ! empty( $data['name'] ) ? $data['name'] : '%user_login% (%user_email%)';

		$date      = current_time( 'Y-m-d' );
		$time      = current_time( 'H:i:s' );
		$unique_id = uniqid();

		$search = [
			'%date%',
			'%time%',
			'%unique_id%',
		];

		$replace = [
			$date,
			$time,
			$unique_id,
		];

		$name = str_replace( $search, $replace, $name_template );

		// Handle form data
		if ( ! empty( $data['form'] ) ) {
			$form = $data['form'];

			$search = array_merge( $search, [
				'%form_title%',
				'%form_id%',
				'%entry_id%',
			] );

			$replace = array_merge( $replace, [
				$form['form_title'],
				$form['form_id'] ?? '',
				! empty( $form['entry_id'] ) ? $form['entry_id'] : '',
			] );

			$name = str_replace( $search, $replace, $name );

		}

		// Handle file data
		if ( ! empty( $data['file'] ) ) {
			$file = $data['file'];

			$search = array_merge( $search, [
				'%file_name%',
				'%file_extension%',
				'%queue_index%',
			] );

			$replace = array_merge( $replace, [
				$file['file_name'],
				$file['file_extension'],
				$file['queue_index'],
			] );

			$name = str_replace( $search, $replace, $name );

		}

		// Handle post data
		if ( ! empty( $data['post'] ) ) {
			$post = $data['post'];

			$post_id       = $post->ID;
			$post_title    = $post->post_title;
			$post_slug     = $post->post_name;
			$post_author   = get_the_author_meta( 'display_name', $post->post_author );
			$post_date     = $post->post_date;
			$post_modified = $post->post_modified;
			$post_type     = $post->post_type;
			$post_status   = $post->post_status;

			$post_categories = get_the_category( $post_id );
			if ( ! is_wp_error( $post_categories ) && ! empty( $post_categories ) ) {
				$post_categories = implode( ', ', wp_list_pluck( $post_categories, 'name' ) );
			} else {
				$post_categories = '';
			}

			$post_tags = get_the_tags( $post_id );
			if ( ! is_wp_error( $post_tags ) && ! empty( $post_tags ) ) {
				$post_tags = implode( ', ', wp_list_pluck( $post_tags, 'name' ) );
			} else {
				$post_tags = '';
			}

			$search = array_merge( $search, [
				'%post_id%',
				'%post_title%',
				'%post_slug%',
				'%post_author%',
				'%post_date%',
				'%post_modified%',
				'%post_type%',
				'%post_status%',
				'%post_category%',
				'%post_tags%',
			] );

			$replace = array_merge( $replace, [
				$post_id,
				$post_title,
				$post_slug,
				$post_author,
				$post_date,
				$post_modified,
				$post_type,
				$post_status,
				$post_categories,
				$post_tags,
			] );

			$name = str_replace( $search, $replace, $name );

			//Check if %post_meta_{key}% is in the name template
			if ( preg_match_all( '/%post_meta_(.*?)%/', $name, $matches ) ) {
				foreach ( $matches[1] as $meta_key ) {
					$meta_key_trimmed = trim( $meta_key );
					$meta_value       = get_post_meta( $post_id, $meta_key_trimmed, true );

					$name = str_replace( '%post_meta_' . $meta_key_trimmed . '%', $meta_value, $name );
				}
			}

		}

		// Handle user data
		if ( ! empty( $data['user'] ) ) {
			$user = $data['user'];


			$user_login   = $user->user_login;
			$user_email   = $user->user_email;
			$display_name = $user->display_name;
			$first_name   = $user->first_name;
			$last_name    = $user->last_name;
			$user_role    = ! empty( $user->roles ) ? implode( ', ', $user->roles ) : '';

			$search = array_merge( $search, [
				'%user_id%',
				'%user_login%',
				'%user_email%',
				'%display_name%',
				'%first_name%',
				'%last_name%',
				'%user_role%',
			] );

			$replace = array_merge( $replace, [
				$user->ID,
				$user_login,
				$user_email,
				$display_name,
				$first_name,
				$last_name,
				$user_role,
			] );

			$name = str_replace( $search, $replace, $name );

			$user_id = $user->ID;

			//Check if %user_meta_{key}% is in the name template
			if ( preg_match_all( '/%user_meta_(.*?)%/', $name, $matches ) ) {
				foreach ( $matches[1] as $meta_key ) {
					$meta_key_trimmed = trim( $meta_key );
					$meta_value       = get_user_meta( $user_id, $meta_key_trimmed, true );

					$name = str_replace( '%user_meta_' . $meta_key_trimmed . '%', $meta_value, $name );
				}

			}


		}

		// Handle wc order data
		if ( ! empty( $data['wc_order'] ) ) {
			$order = $data['wc_order'];

			$order_id = $order->get_id();

			$order_date = $order->get_date_created()->date( 'Y-m-d' );

			$search = array_merge( $search, [
				'%wc_order_id%',
				'%wc_order_date%',
			] );

			$replace = array_merge( $replace, [
				$order_id,
				$order_date,
			] );

			$name = str_replace( $search, $replace, $name );

			//Check if %wc_order_meta_{key}% is in the name template
			if ( preg_match_all( '/%wc_order_meta_(.*?)%/', $name, $matches ) ) {

				foreach ( $matches[1] as $meta_key ) {
					$meta_key_trimmed = trim( $meta_key );
					// CRUD access works with both HPOS and legacy order storage.
					$getter = 'get_' . ltrim( $meta_key_trimmed, '_' );
					$internal_keys = $order->get_data_store()->get_internal_meta_keys();
					$meta_value = in_array( $meta_key_trimmed, $internal_keys, true ) && is_callable( [ $order, $getter ] )
						? $order->$getter()
						: $order->get_meta( $meta_key_trimmed, true );

					$name = str_replace( '%wc_order_meta_' . $meta_key_trimmed . '%', $meta_value, $name );
				}

			}
		}

		// Handle wc product data
		if ( ! empty( $data['wc_product'] ) ) {
			$product = $data['wc_product'];

			$product_id            = $product->get_id();
			$product_name          = $product->get_name();
			$product_sku           = $product->get_sku();
			$product_slug          = $product->get_slug();
			$product_price         = $product->get_price();
			$product_sale_price    = $product->get_sale_price();
			$product_regular_price = $product->get_regular_price();
			$product_type          = $product->get_type();
			$product_status        = $product->get_status();

			$product_category_ids = $product->get_category_ids();
			$product_tag_ids      = $product->get_tag_ids();

			$product_categories = array();
			foreach ( $product_category_ids as $category_id ) {
				$term = get_term( $category_id, 'product_cat' );
				if ( ! is_wp_error( $term ) && $term ) {
					$product_categories[] = $term->name;
				}
			}

			$product_tags = array();
			foreach ( $product_tag_ids as $tag_id ) {
				$term = get_term( $tag_id, 'product_tag' );
				if ( ! is_wp_error( $term ) && $term ) {
					$product_tags[] = $term->name;
				}
			}

			$product_categories = implode( ', ', $product_categories );
			$product_tags       = implode( ', ', $product_tags );

			$search = array_merge( $search, [
				'%wc_product_id%',
				'%wc_product_name%',
				'%wc_product_sku%',
				'%wc_product_slug%',
				'%wc_product_price%',
				'%wc_product_sale_price%',
				'%wc_product_regular_price%',
				'%wc_product_categories%',
				'%wc_product_tags%',
				'%wc_product_type%',
				'%wc_product_status%',
			] );

			$replace = array_merge( $replace, [
				$product_id,
				$product_name,
				$product_sku,
				$product_slug,
				$product_price,
				$product_sale_price,
				$product_regular_price,
				$product_categories,
				$product_tags,
				$product_type,
				$product_status,
			] );

			$name = str_replace( $search, $replace, $name );

			//Check if %wc_product_meta_{key}% is in the name template
			if ( preg_match_all( '/%wc_product_meta_(.*?)%/', $name, $matches ) ) {
				foreach ( $matches[1] as $meta_key ) {
					$meta_key_trimmed = trim( $meta_key );
					$meta_value       = get_post_meta( $product_id, $meta_key_trimmed, true );

					$name = str_replace( '%wc_product_meta_' . $meta_key_trimmed . '%', $meta_value, $name );
				}

			}

		}

		// Handle extra tag values
		if ( ! empty( $extra_tag_values ) ) {
			$name = str_replace( array_keys( $extra_tag_values ), array_values( $extra_tag_values ), $name );
		}

		return $name;
	}
}
