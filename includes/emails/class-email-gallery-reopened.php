<?php
class SPC_Email_Gallery_Reopened extends SPC_Email {

	function init() {

		$this->id          = 'gallery-reopened';
		$this->class       = get_class( $this );
		$this->name        = __( 'Gallery Reopened', 'sunshine-photo-cart' );
		$this->description = __( 'Email sent to a customer with a private link that reopens an expired gallery for them', 'sunshine-photo-cart' );
		/* translators: %s is the gallery name */
		$this->subject = sprintf( __( '%s is open for you again', 'sunshine-photo-cart' ), '[gallery_name]' );
		/* translators: [gallery_name] is a template tag replaced with the gallery's name. Keep it as is. */
		$this->default_message = __( 'Good news! [gallery_name] has been reopened just for you, so you can take another look and order any photos you\'d like.', 'sunshine-photo-cart' );

		$this->add_search_replace(
			array(
				'gallery_name' => '',
				'gallery_url'  => '',
				'end_date'     => '',
			)
		);

	}

	/**
	 * Email someone their reopen link.
	 *
	 * @param SPC_Gallery $gallery The expired gallery.
	 * @param array       $link    The link, from SPC_Gallery::add_reopen_link().
	 * @param string      $email   Where to send it.
	 * @return bool True when the email went out.
	 */
	public function trigger( $gallery, $link, $email ) {

		$this->set_template( $this->id );
		$this->set_subject( $this->get_subject() );

		$this->add_recipient( $email );

		$end_date = wp_date( get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ), $link['end'] );

		$reopen_url = $gallery->get_reopen_url( $link );

		$this->add_args(
			array(
				'gallery'    => $gallery,
				'reopen_url' => $reopen_url,
				'end_date'   => $end_date,
			)
		);

		$this->add_search_replace(
			array(
				'gallery_name' => $gallery->get_name(),
				'gallery_url'  => $reopen_url,
				'end_date'     => $end_date,
			)
		);

		$this->send();
		return $this->was_sent();

	}

}
