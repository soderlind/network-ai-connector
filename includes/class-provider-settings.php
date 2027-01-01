<?php

namespace Soderlind\Network_AI_Connector;

use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;

defined( 'ABSPATH' ) || exit;

final class Provider_Settings {
	/** @var array<string, class-string<ApiKeyRequestAuthentication>> */
	private static array $authentication_classes = array();

	/** @var array<string, array> */
	private static array $definitions = array();

	private static string $definitions_key = '';

	public static function remember_authentication( string $id, ?object $authentication ): void {
		// Core's generic replacement must not erase a provider's custom authentication.
		if ( $authentication instanceof ApiKeyRequestAuthentication
			&& ! $authentication instanceof Network_Authentication
			&& ApiKeyRequestAuthentication::class !== get_class( $authentication ) ) {
			self::$authentication_classes[ $id ] = get_class( $authentication );
		}
	}

	/** @return array<string, array> */
	public static function definitions(): array {
		// Older versions of the Azure plugin cannot list deployments or tell a deployment's name from its model.
		$lists_azure_deployments = method_exists( '\AzureAiFoundry\Metadata\Deployments', 'fetch' );

		// Plugin::enforce() runs on every switch_blog, so rebuild only when something the result depends on changes.
		$hook = $GLOBALS['wp_filter']['network_ai_connector_provider_settings'] ?? null;
		$key  = implode(
			'|',
			array(
				Plugin::network_id(),
				get_locale(),
				spl_object_id( get_translations_for_domain( 'network-ai-connector' ) ),
				(int) $lists_azure_deployments,
				$hook instanceof \WP_Hook ? md5( (string) wp_json_encode( array_map( 'array_keys', $hook->callbacks ) ) ) : '',
			)
		);
		if ( $key !== self::$definitions_key ) {
			self::$definitions     = self::build_definitions( $lists_azure_deployments );
			self::$definitions_key = $key;
		}
		return self::$definitions;
	}

	/** @return array<string, array> */
	private static function build_definitions( bool $lists_azure_deployments ): array {
		return apply_filters(
			'network_ai_connector_provider_settings',
			array(
				'azure-ai-foundry' => array(
					'name'           => 'Azure AI Foundry',
					'plugin'         => 'ai-provider-for-azure-ai-foundry/ai-provider-for-azure-ai-foundry.php',
					'key_option'     => 'connectors_ai_azure_ai_foundry_api_key',
					'key_class'      => '\AzureAiFoundry\Http\AzureAiFoundryRequestAuthentication',
					'script_module'  => 'azure-ai-foundry/connectors',
					'blocked_routes' => array( '/azure-ai-foundry/v1/detect' ),
					'resolve_key'    => static fn(): string => \AzureAiFoundry\Settings\SettingsManager::instance()->get_real_api_key(),
					'detect'         => $lists_azure_deployments ? array(
						'label'    => __( 'Get deployments from Azure', 'network-ai-connector' ),
						'callback' => array( self::class, 'detect_azure_deployments' ),
					) : null,
					'fields'         => array(
						'endpoint'     => array(
							'label'    => __( 'Endpoint URL', 'network-ai-connector' ),
							'type'     => 'url',
							'required' => true,
							'option'   => 'connectors_ai_azure_ai_foundry_endpoint',
						),
						'model_name'   => array(
							'label'  => __( 'Deployment names (comma-separated)', 'network-ai-connector' ),
							'help'   => $lists_azure_deployments ? __( 'The first deployment of each type is the default. Write name=model when the name differs from the model.', 'network-ai-connector' ) : '',
							'type'   => 'text',
							'option' => 'connectors_ai_azure_ai_foundry_model_name',
						),
						'capabilities' => array(
							'label'   => __( 'Capabilities', 'network-ai-connector' ),
							'type'    => 'choices',
							'option'  => 'connectors_ai_azure_ai_foundry_capabilities',
							'default' => array( 'text_generation', 'chat_history' ),
							'choices' => array(
								'text_generation',
								'chat_history',
								'image_generation',
								'embedding_generation',
								'text_to_speech_conversion',
							),
						),
					),
				),
				'ollama'           => array(
					'name'         => 'Ollama',
					'plugin'       => 'ai-provider-for-ollama/plugin.php',
					'key_option'   => 'connectors_ai_ollama_api_key',
					'key_optional' => true,
					'fields'       => array(
						'host' => array(
							'label'    => __( 'Host URL', 'network-ai-connector' ),
							'type'     => 'url',
							'required' => true,
							'default'  => 'http://localhost:11434',
							'option'   => 'ai_provider_for_ollama_settings',
							'path'     => 'host',
						),
					),
				),
			)
		);
	}

	/**
	 * Asks Azure which deployments the resource has. Nothing is saved.
	 *
	 * @param array<string, mixed> $configuration Submitted settings.
	 * @param string               $key           API key.
	 * @return array{configuration: array<string, mixed>, message: string}|\WP_Error
	 */
	public static function detect_azure_deployments( array $configuration, string $key ): array|\WP_Error {
		$found = \AzureAiFoundry\Metadata\Deployments::fetch( $configuration['endpoint'], $key );
		if ( null === $found ) {
			return new \WP_Error( 'detection_failed', __( 'Azure did not return a list of deployments. Check the endpoint and the API key, or enter the deployment names yourself.', 'network-ai-connector' ) );
		}

		$capabilities = array();
		foreach ( $found['usable'] as $model ) {
			array_push(
				$capabilities,
				...match ( \AzureAiFoundry\Metadata\Deployments::type_of( $model ) ) {
					'text'      => array( 'text_generation', 'chat_history' ),
					'image'     => array( 'image_generation' ),
					'embedding' => array( 'embedding_generation' ),
					'tts'       => array( 'text_to_speech_conversion' ),
					default     => array(),
				}
			);
		}

		// Deployments already in the form keep their order, because the first of each type is the default.
		$deployments = \AzureAiFoundry\Metadata\Deployments::order( $found['usable'], \AzureAiFoundry\Metadata\Deployments::parse( $configuration['model_name'] ) );
		$message     = $deployments ? sprintf(
			/* translators: %d: Number of deployments. */
			_n( 'Found %d deployment. Check the settings, then select Save.', 'Found %d deployments. Check the settings, then select Save.', count( $deployments ), 'network-ai-connector' ),
			count( $deployments )
		) : __( 'This Azure resource has no deployments that the provider plugin can use.', 'network-ai-connector' );
		if ( $found['skipped'] ) {
			$message .= ' ' . sprintf(
				/* translators: %s: Comma-separated deployment names. */
				__( 'Left out because they are retired or not supported: %s.', 'network-ai-connector' ),
				implode( ', ', $found['skipped'] )
			);
		}
		return array(
			'configuration' => array(
				'model_name'   => \AzureAiFoundry\Metadata\Deployments::format( $deployments ),
				'capabilities' => array_values( array_unique( $capabilities ) ),
			),
			'message'       => $message,
		);
	}

	/** @return array<string, array> */
	public static function built_in_runtime_integrations(): array {
		require_once __DIR__ . '/class-ollama-runtime.php';
		return array(
			'ollama' => array(
				'apply'                         => array( new Ollama_Runtime(), 'apply' ),
				'restore_without_configuration' => true,
			),
		);
	}

	/** @return array<string, mixed> */
	public static function configuration( string $id ): array {
		$configurations = get_network_option( Plugin::network_id(), Plugin::CONFIG_OPTION, array() );
		if ( ! is_array( $configurations ) || ( isset( $configurations[ $id ] ) && ! is_array( $configurations[ $id ] ) ) ) {
			throw new \UnexpectedValueException( 'Invalid network provider configuration.' );
		}
		return $configurations[ $id ] ?? array();
	}

	public static function enabled( string $id ): bool {
		// Like the site Connectors page, optional-key providers work with their defaults until configured.
		return '' !== ( Plugin::keys()[ $id ] ?? '' )
			|| true === ( self::configuration( $id )['enabled'] ?? false )
			|| ! empty( self::definitions()[ $id ]['key_optional'] );
	}

	public static function authentication( string $id, string $key ): ApiKeyRequestAuthentication {
		$class = self::definitions()[ $id ]['key_class'] ?? self::$authentication_classes[ $id ] ?? ApiKeyRequestAuthentication::class;
		if ( ! is_a( $class, ApiKeyRequestAuthentication::class, true ) ) {
			throw new \LogicException( 'The network provider authentication class must extend ApiKeyRequestAuthentication.' );
		}
		return new $class( $key );
	}
}
