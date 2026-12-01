<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\MediaModeration\Services;

use LogicException;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\MediaModeration\PhotoDNA\IMediaModerationPhotoDNAServiceProvider;
use MediaWiki\Extension\MediaModeration\PhotoDNA\MediaModerationPhotoDNAResponseHandler;
use MediaWiki\Extension\MediaModeration\PhotoDNA\Response;
use MediaWiki\FileRepo\File\ArchivedFile;
use MediaWiki\FileRepo\File\File;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWiki\Json\FormatJson;
use MediaWiki\Language\RawMessage;
use MediaWiki\Status\StatusFormatter;
use MediaWiki\WikiMap\WikiMap;
use Psr\Log\LoggerInterface;
use StatusValue;
use Wikimedia\Stats\StatsFactory;

/**
 * Service for interacting with Microsoft PhotoDNA API.
 *
 * @see https://developer.microsoftmoderator.com/docs/services/57c7426e2703740ec4c9f4c3/operations/57c7426f27037407c8cc69e6
 */
class MediaModerationPhotoDNAServiceProvider implements IMediaModerationPhotoDNAServiceProvider {

	use MediaModerationPhotoDNAResponseHandler;

	public const CONSTRUCTOR_OPTIONS = [
		'MediaModerationPhotoDNAUrl',
		'MediaModerationPhotoDNASubscriptionKey',
		'MediaModerationHttpProxy',
	];

	private readonly string $photoDNAUrl;
	private readonly ?string $httpProxy;
	private readonly string $photoDNASubscriptionKey;

	public function __construct(
		ServiceOptions $options,
		private readonly HttpRequestFactory $httpRequestFactory,
		private readonly StatsFactory $statsFactory,
		private readonly MediaModerationImageContentsLookup $mediaModerationImageContentsLookup,
		private readonly StatusFormatter $statusFormatter,
		private readonly LoggerInterface $logger,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->photoDNAUrl = $options->get( 'MediaModerationPhotoDNAUrl' );
		$this->photoDNASubscriptionKey = $options->get( 'MediaModerationPhotoDNASubscriptionKey' );
		$this->httpProxy = $options->get( 'MediaModerationHttpProxy' );
	}

	/** @inheritDoc */
	public function check( $file ): StatusValue {
		$requestStatus = $this->getRequest( $file );
		if ( !$requestStatus->isGood() ) {
			return $requestStatus;
		}
		/** @var MWHttpRequest $request */
		$request = $requestStatus->getValue();
		$start = microtime( true );
		$status = $request->execute();
		$delay = microtime( true ) - $start;
		$wiki = WikiMap::getCurrentWikiId();
		$this->statsFactory->withComponent( 'MediaModeration' )
			->getTiming( 'photo_dna_request_time' )
			->setLabel( 'wiki', $wiki )
			->observeSeconds( $delay );
		$this->statsFactory->withComponent( 'MediaModeration' )
			->getCounter( 'photo_dna_http_status_code_total' )
			->setLabel( 'wiki', $wiki )
			->setLabel( 'status_code', strval( $request->getStatus() ) )
			->increment();
		if ( !$status->isOK() ) {
			// Something went badly wrong.
			$errorMessage = FormatJson::decode( $request->getContent(), true );
			if ( is_array( $errorMessage ) && isset( $errorMessage['message'] ) ) {
				$errorMessage = $errorMessage['message'];
			} else {
				$errorMessage = 'Unable to get JSON in response from PhotoDNA';
				$this->logUnparsableResponse(
					'PhotoDNA returned HTTP {http_status} error with no JSON error message for {file}',
					$file,
					$request
				);
			}
			$this->statsFactory->withComponent( 'MediaModeration' )
				->getCounter( 'photo_dna_response_parse_error_total' )
				->setLabel( 'wiki', $wiki )
				->increment();

			return StatusValue::newFatal(
				new RawMessage(
					'PhotoDNA returned HTTP ' . $request->getStatus() . ' error: ' . $errorMessage
				)
			);
		}
		$rawResponse = $request->getContent();
		$jsonParseStatus = FormatJson::parse( $rawResponse, FormatJson::FORCE_ASSOC );
		$responseJson = $jsonParseStatus->getValue();
		if ( !$jsonParseStatus->isOK() || !is_array( $responseJson ) ) {
			$this->statsFactory->withComponent( 'MediaModeration' )
				->getCounter( 'photo_dna_response_parse_error_total' )
				->setLabel( 'wiki', $wiki )
				->increment();
			$this->logUnparsableResponse(
				'PhotoDNA returned an invalid JSON body for {file}',
				$file,
				$request
			);
			return StatusValue::newFatal( new RawMessage(
				'PhotoDNA returned an invalid JSON body for ' . $file->getName() . '. Parse error: ' .
				$this->statusFormatter->getWikiText( $jsonParseStatus )
			) );
		}
		$response = Response::newFromArray( $responseJson, $rawResponse );
		$this->statsFactory->withComponent( 'MediaModeration' )
			->getCounter( 'photo_dna_status_code_total' )
			->setLabel( 'wiki', $wiki )
			->setLabel( 'status_code', strval( $response->getStatusCode() ) )
			->increment();
		return $this->createStatusFromResponse( $response );
	}

	/**
	 * Log a PhotoDNA response which could not be parsed, including the response body
	 * so that the cause of the parse failure can be investigated.
	 */
	private function logUnparsableResponse(
		string $message,
		File|ArchivedFile $file,
		MWHttpRequest $request
	): void {
		$rawResponse = $request->getContent();
		$this->logger->warning( $message, [
			'file' => $file->getName(),
			'http_status' => $request->getStatus(),
			'response_content_type' => $request->getResponseHeader( 'content-type' ),
			'response_length' => strlen( $rawResponse ),
			'response_body' => substr( $rawResponse, 0, 2000 ),
		] );
	}

	/**
	 * @param File|ArchivedFile $file
	 * @return StatusValue
	 */
	private function getRequest( $file ): StatusValue {
		if ( !$this->photoDNASubscriptionKey ) {
			throw new LogicException( '$wgMediaModerationPhotoDNASubscriptionKey API key is not set' );
		}

		$imageContentsStatus = $this->mediaModerationImageContentsLookup->getImageContents( $file );
		if ( !$imageContentsStatus->isOK() ) {
			// Hide the thumbnail contents and mime type from the caller of ::getRequest by
			// creating a standard StatusValue and merging the ImageContentsStatus into it.
			// This is done as these values will be null if we have reached here.
			return StatusValue::newGood()->merge( $imageContentsStatus );
		}
		$options = [
			'method' => 'POST',
			'postData' => $imageContentsStatus->getImageContents(),
			'userAgent' => $this->httpRequestFactory->getUserAgent() . ' MediaModeration-PhotoDNA',
		];
		if ( $this->httpProxy ) {
			$options['proxy'] = $this->httpProxy;
		}
		$request = $this->httpRequestFactory->create(
			$this->photoDNAUrl,
			$options,
			__METHOD__
		);
		$request->setHeader( 'Content-Type', $imageContentsStatus->getMimeType() );
		$request->setHeader( 'Ocp-Apim-Subscription-Key', $this->photoDNASubscriptionKey );
		return StatusValue::newGood( $request );
	}
}
