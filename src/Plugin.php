<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * Main Plugin Bootstrap Class
 * 
 * Instantiates and registers all modules required for the plugin.
 */
class Plugin {
    private Config $config;
    private Assets $assets;
    private Shortcode $shortcode;
    private ConfigResolver $configResolver;
    private PostType $postType;
    private RestApi $restApi;
    private Blocks $blocks;
    private QueryManager $queryManager;
    private QueryScheduler $queryScheduler;
    private ImportExport $importExport;

    /**
     * Initializes the plugin components.
     * 
     * @param string $pluginFilePath Path to the main plugin file.
     */
    public function __construct(string $pluginFilePath) {
        $this->config = new Config($pluginFilePath);
        
        $this->assets = new Assets($this->config);
        $this->shortcode = new Shortcode($this->config);
        $this->configResolver = new ConfigResolver($this->config);
        $this->postType = new PostType($this->config);
        $this->restApi = new RestApi($this->config);
        $this->blocks = new Blocks($this->config);
        $this->queryManager = new QueryManager($this->config);
        $this->queryScheduler = new QueryScheduler($this->config);
        $this->importExport = new ImportExport($this->config);
    }

    /**
     * Triggers the registration hooks for all plugin components.
     */
    public function init(): void {
        $this->assets->register();
        $this->shortcode->register();
        $this->configResolver->register();
        $this->postType->register();
        $this->queryManager->register();
        $this->queryScheduler->register();
        $this->importExport->register();
        $this->restApi->register();
        $this->blocks->register();

        if (defined('WP_CLI') && \WP_CLI) {
            \WP_CLI::add_command('comyli', new CliCommand($this->config, $this->importExport));
        }
    }
}
