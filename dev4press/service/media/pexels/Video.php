<?php

namespace Dev4Press\v57\Service\Media\Pexels;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Video {
	public $id;
	public $url;
	public $name;

	public $videos;

	public $user;

	public function __construct( $response ) {
		$this->id   = $response->id;
		$this->url  = $response->url;
		$this->user = $response->user;

		preg_match( '/pexels\.com\/photo\/(.+?)-\d+?\//', $this->url, $output );

		if ( ! empty( $output ) && isset( $output[1] ) ) {
			$this->name = str_replace( '-', ' ', $output[1] );
			$this->name = ucfirst( $this->name );
		}

		foreach ( $response->video_files as $video ) {
			$video->url = $video->link;
			unset( $video->link );

			$video->preview = 'https://i.vimeocdn.com/video/' . $video->id . '_' . $video->width . 'x' . $video->height . '.jpg';

			$this->videos[] = $video;
		}
	}
}
