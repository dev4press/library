<?php

namespace Dev4Press\v57\Service\Media\Pixabay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Video {
	public $id;
	public $type;
	public $url;
	public $likes;
	public $views;
	public $downloads;
	public $favorites;
	public $comments;
	public $tags;
	public $name;

	public $vimeo_id;

	public $user;

	public function __construct( $response ) {
		$this->id        = $response->id;
		$this->vimeo_id  = $response->picture_id;
		$this->type      = $response->type;
		$this->url       = $response->pageURL;
		$this->likes     = $response->likes ?? 0;
		$this->views     = $response->views ?? 0;
		$this->downloads = $response->downloads ?? 0;
		$this->favorites = $response->favorites ?? 0;
		$this->comments  = $response->comments ?? 0;

		$this->user = (object) array(
			'id'    => $response->user_id,
			'name'  => $response->user,
			'image' => (object) array( 'url' => $response->userImageURL ),
		);

		$this->tags = explode( ',', $response->tags );
		$this->tags = array_map( 'trim', $this->tags );

		$this->name = ucwords( join( ' ', $this->tags ) );

		foreach ( $response->videos as $key => $video ) {
			$video->preview = 'https://i.vimeocdn.com/video/' . $this->vimeo_id . '_' . $video->width . 'x' . $video->height . '.jpg';

			$this->$key = $video;
		}
	}
}
