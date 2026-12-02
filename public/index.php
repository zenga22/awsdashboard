<?php

/**
 * AWS Dashboard – Main Entry Point / Router
 *
 * All requests are routed through this file.
 * Run with: php -S localhost:8080 -t public/
 */

declare(strict_types=1);

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    exit('Dependencies are not installed. Run "composer install" in the project root.');
}
require_once $autoload;

if (!class_exists(\Aws\Sdk::class)) {
    http_response_code(500);
    exit('The AWS SDK for PHP is not installed. Run "composer install" in the project root.');
}

// ---------------------------------------------------------------------------
// AWS configuration – point the SDK at the shared AWS config/credentials files
// so it can find profiles when running as the web server user.
// ---------------------------------------------------------------------------
putenv('AWS_CONFIG_FILE=/var/www/.aws/config');
putenv('AWS_SHARED_CREDENTIALS_FILE=/var/www/.aws/credentials');

use AwsDashboard\Config\ProfileManager;
use AwsDashboard\Exception\AwsException;
use AwsDashboard\Services\AwsClientFactory;
use AwsDashboard\Services\Ec2Service;
use AwsDashboard\Services\S3Service;

// ---------------------------------------------------------------------------
// Base path – auto-detected from SCRIPT_NAME so the app works in a
// sub-directory (e.g. /awsdashboard/) or at the document root (/).
// ---------------------------------------------------------------------------
define('BASE_PATH', rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/');

// ---------------------------------------------------------------------------
// Session & CSRF
// ---------------------------------------------------------------------------
session_start();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function verifyCsrf(): bool
{
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

// ---------------------------------------------------------------------------
// Config
// ---------------------------------------------------------------------------
$profileManager = new ProfileManager();
$profiles       = $profileManager->getProfiles();
$allRegions     = $profileManager->getAllRegions();

// Determine current profile and region from query string
$currentProfile = $_GET['profile'] ?? $_POST['profile'] ?? 'default';
if (!$profileManager->validateProfile($currentProfile)) {
    $currentProfile = $profiles[0]['name'] ?? 'default';
}

$regions = $profileManager->getRegionsForProfile($currentProfile);
$currentRegion = $_GET['region'] ?? $_POST['region'] ?? ($regions[0] ?? 'us-east-1');
if (!in_array($currentRegion, $regions, true)) {
    $currentRegion = $regions[0] ?? 'us-east-1';
}

// S3 bucket pages use the bucket's own region, which need not be one of the
// profile's configured regions (e.g. buckets listed under "All Regions").
// Keep the raw requested value for S3Service::resolveBucketRegion().
$requestedRegion = $_GET['region'] ?? $_POST['region'] ?? null;

// ---------------------------------------------------------------------------
// Services
// ---------------------------------------------------------------------------
$awsClients = new AwsClientFactory(['http' => ['connect_timeout' => 5, 'timeout' => 30]]);
$ec2 = new Ec2Service($awsClients);
$s3  = new S3Service($awsClients);

// ---------------------------------------------------------------------------
// Flash messages
// ---------------------------------------------------------------------------
$flashSuccess = $_SESSION['flash_success'] ?? null;
$flashError   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Expose base path for templates
$basePath = BASE_PATH;

// ---------------------------------------------------------------------------
// Handle POST actions (reboot, delete, etc.)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!verifyCsrf()) {
        $_SESSION['flash_error'] = 'Invalid CSRF token. Please try again.';
        header('Location: ' . htmlspecialchars($_SERVER['REQUEST_URI']));
        exit;
    }

    switch ($action) {
        case 'reboot':
            $instanceId = $_POST['instance_id'] ?? '';
            $result = $ec2->rebootInstance($currentProfile, $currentRegion, $instanceId);
            if ($result['success']) {
                $_SESSION['flash_success'] = $result['message'];
            } else {
                $_SESSION['flash_error'] = $result['message'];
            }
            // Redirect back
            $returnPage = isset($_POST['return_page']) ? $_POST['return_page'] : 'ec2-instances';
            header('Location: ' . BASE_PATH . '?page=' . urlencode($returnPage) .
                   '&profile=' . urlencode($currentProfile) .
                   '&region=' . urlencode($currentRegion));
            exit;

        case 'delete_object':
            $bucket = $_POST['bucket'] ?? '';
            $key    = $_POST['key'] ?? '';
            $bucketRegion = $currentRegion;
            try {
                $bucketRegion = $s3->resolveBucketRegion($currentProfile, $bucket, $requestedRegion);
                $result = $s3->deleteObject($currentProfile, $bucketRegion, $bucket, $key);
            } catch (AwsException $e) {
                $result = ['success' => false, 'message' => $e->getUserMessage()];
            } catch (\InvalidArgumentException $e) {
                $result = ['success' => false, 'message' => $e->getMessage()];
            }
            if ($result['success']) {
                $_SESSION['flash_success'] = $result['message'];
            } else {
                $_SESSION['flash_error'] = $result['message'];
            }
            // Redirect to parent folder
            $parentPrefix = dirname($key);
            $parentPrefix = ($parentPrefix === '.' || $parentPrefix === '') ? '' : $parentPrefix . '/';
            header('Location: ' . BASE_PATH . '?page=s3-objects' .
                   '&profile=' . urlencode($currentProfile) .
                   '&region=' . urlencode($bucketRegion) .
                   '&bucket=' . urlencode($bucket) .
                   '&prefix=' . urlencode($parentPrefix));
            exit;
    }

    // Unknown action – redirect home
    header('Location: ' . BASE_PATH . '?page=dashboard&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion));
    exit;
}

// ---------------------------------------------------------------------------
// Routing (GET)
// ---------------------------------------------------------------------------
$page = $_GET['page'] ?? 'dashboard';

// Common template vars
$activeNav   = $page;
$breadcrumbs = [];
$pageTitle   = 'Dashboard';

// Prepare page-specific data and render
try {

switch ($page) {

    // -----------------------------------------------------------------------
    // Dashboard
    // -----------------------------------------------------------------------
    case 'dashboard':
        $pageTitle   = 'Dashboard';
        $activeNav   = 'dashboard';
        $breadcrumbs = [['label' => 'Dashboard', 'url' => null]];

        $ec2Summary   = $ec2->getInstanceSummary($currentProfile, $currentRegion);
        $s3Buckets    = $s3->getBuckets($currentProfile, $currentRegion);
        $s3BucketCount = count($s3Buckets);

        $content = function () use (
            $ec2Summary, $s3BucketCount, $currentProfile, $currentRegion, $regions, $allRegions
        ) {
            require __DIR__ . '/../templates/dashboard/index.php';
        };
        break;

    // -----------------------------------------------------------------------
    // EC2 Instances
    // -----------------------------------------------------------------------
    case 'ec2-instances':
        $pageTitle   = 'EC2 Instances';
        $activeNav   = 'ec2-instances';
        $breadcrumbs = [
            ['label' => 'EC2', 'url' => null],
            ['label' => 'Instances', 'url' => null],
        ];

        $instances = $ec2->getInstances($currentProfile, $currentRegion);
        $summary   = $ec2->summarize($instances);

        $content = function () use (
            $instances, $summary, $currentProfile, $currentRegion, $regions, $allRegions, $csrfToken
        ) {
            require __DIR__ . '/../templates/ec2/instances.php';
        };
        break;

    // -----------------------------------------------------------------------
    // EC2 Instance Detail
    // -----------------------------------------------------------------------
    case 'ec2-detail':
        $instanceId = $_GET['instance'] ?? '';
        $instance   = $ec2->getInstance($currentProfile, $currentRegion, $instanceId);

        if (!$instance) {
            $_SESSION['flash_error'] = 'Instance not found.';
            header('Location: ' . BASE_PATH . '?page=ec2-instances&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion));
            exit;
        }

        $pageTitle   = 'Instance: ' . ($instance['Name'] ?: $instance['InstanceId']);
        $activeNav   = 'ec2-instances';
        $breadcrumbs = [
            ['label' => 'EC2',       'url' => BASE_PATH . '?page=ec2-instances&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion)],
            ['label' => 'Instances', 'url' => BASE_PATH . '?page=ec2-instances&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion)],
            ['label' => $instance['InstanceId'], 'url' => null],
        ];

        $content = function () use ($instance, $currentProfile, $currentRegion, $csrfToken) {
            require __DIR__ . '/../templates/ec2/detail.php';
        };
        break;

    // -----------------------------------------------------------------------
    // EC2 Reserved Instances
    // -----------------------------------------------------------------------
    case 'ec2-reserved':
        $pageTitle   = 'Reserved Instances';
        $activeNav   = 'ec2-reserved';
        $breadcrumbs = [
            ['label' => 'EC2', 'url' => null],
            ['label' => 'Reserved Instances', 'url' => null],
        ];

        $reservedInstances = $ec2->getReservedInstances($currentProfile, $currentRegion);

        $content = function () use (
            $reservedInstances, $currentProfile, $currentRegion, $regions, $allRegions
        ) {
            require __DIR__ . '/../templates/ec2/reserved.php';
        };
        break;

    // -----------------------------------------------------------------------
    // S3 Buckets
    // -----------------------------------------------------------------------
    case 's3-buckets':
        $pageTitle    = 'S3 Buckets';
        $activeNav    = 's3-buckets';
        $regionFilter = $_GET['filter'] ?? 'region';
        $breadcrumbs  = [
            ['label' => 'S3', 'url' => null],
            ['label' => 'Buckets', 'url' => null],
        ];

        if ($regionFilter === 'all') {
            $buckets = $s3->getBuckets($currentProfile);
        } else {
            $buckets = $s3->getBuckets($currentProfile, $currentRegion);
        }

        $content = function () use (
            $buckets, $currentProfile, $currentRegion, $regions, $allRegions, $regionFilter
        ) {
            require __DIR__ . '/../templates/s3/buckets.php';
        };
        break;

    // -----------------------------------------------------------------------
    // S3 Bucket Browser (objects)
    // -----------------------------------------------------------------------
    case 's3-objects':
        $bucket = $_GET['bucket'] ?? '';
        $prefix = $_GET['prefix'] ?? '';
        $token  = $_GET['token'] ?? null;

        $pageTitle = 'S3: ' . $bucket;
        $activeNav = 's3-buckets';
        $breadcrumbs = [
            ['label' => 'S3',      'url' => BASE_PATH . '?page=s3-buckets&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion)],
            ['label' => 'Buckets', 'url' => BASE_PATH . '?page=s3-buckets&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion)],
            ['label' => $bucket,   'url' => null],
        ];

        $bucketRegion  = $s3->resolveBucketRegion($currentProfile, $bucket, $requestedRegion);
        $objectData    = $s3->listObjects($currentProfile, $bucketRegion, $bucket, $prefix, $token);
        $bucketSummary = $s3->getBucketSizeSummary($currentProfile, $bucketRegion, $bucket);

        $content = function () use (
            $bucket, $prefix, $objectData, $bucketSummary, $currentProfile, $bucketRegion
        ) {
            require __DIR__ . '/../templates/s3/objects.php';
        };
        break;

    // -----------------------------------------------------------------------
    // S3 Object Detail
    // -----------------------------------------------------------------------
    case 's3-detail':
        $bucket = $_GET['bucket'] ?? '';
        $key    = $_GET['key'] ?? '';

        $bucketRegion = $s3->resolveBucketRegion($currentProfile, $bucket, $requestedRegion);

        $pageTitle = 'Object: ' . basename($key);
        $activeNav = 's3-buckets';
        $breadcrumbs = [
            ['label' => 'S3',      'url' => BASE_PATH . '?page=s3-buckets&profile=' . urlencode($currentProfile) . '&region=' . urlencode($currentRegion)],
            ['label' => $bucket,   'url' => BASE_PATH . '?page=s3-objects&profile=' . urlencode($currentProfile) . '&region=' . urlencode($bucketRegion) . '&bucket=' . urlencode($bucket)],
            ['label' => basename($key), 'url' => null],
        ];

        $objectDetails = $s3->getObjectDetails($currentProfile, $bucketRegion, $bucket, $key);
        $downloadUrl   = $s3->getDownloadUrl($currentProfile, $bucketRegion, $bucket, $key);

        $content = function () use (
            $bucket, $key, $objectDetails, $downloadUrl, $currentProfile, $bucketRegion, $csrfToken
        ) {
            require __DIR__ . '/../templates/s3/detail.php';
        };
        break;

    // -----------------------------------------------------------------------
    // 404
    // -----------------------------------------------------------------------
    default:
        $pageTitle   = 'Not Found';
        $breadcrumbs = [['label' => '404', 'url' => null]];
        $content = function () {
            echo '<div class="empty-state"><div class="icon">&#9888;</div>';
            echo '<p>Page not found.</p>';
            echo '<a href="' . BASE_PATH . '?page=dashboard" class="btn btn-primary" style="margin-top:16px;">Go to Dashboard</a></div>';
        };
        break;
}

} catch (AwsException $e) {
    $flashError = $e->getUserMessage();
    $pageTitle  = 'Error';
    $content    = function () use ($e) {
        echo '<div class="empty-state">';
        echo '<div class="icon">&#9888;</div>';
        echo '<h2>AWS Error</h2>';
        echo '<p>' . htmlspecialchars($e->getUserMessage()) . '</p>';
        echo '<details style="margin-top:12px;text-align:left;max-width:600px;">';
        echo '<summary style="cursor:pointer;color:#687078;">Technical Details</summary>';
        echo '<pre style="margin-top:8px;padding:12px;background:#f8f8f8;border-radius:4px;font-size:12px;overflow-x:auto;">';
        echo 'Service:  ' . htmlspecialchars($e->getAwsService()) . "\n";
        echo 'Operation: ' . htmlspecialchars($e->getAwsCommand()) . "\n";
        echo 'Code:      ' . htmlspecialchars($e->getErrorCode()) . "\n";
        if ($e->getRawOutput()) {
            echo "\nSDK message:\n" . htmlspecialchars($e->getRawOutput());
        }
        echo '</pre></details>';
        echo '<a href="' . BASE_PATH . '?page=dashboard" class="btn btn-primary" style="margin-top:16px;">Go to Dashboard</a>';
        echo '</div>';
    };
} catch (\InvalidArgumentException $e) {
    $flashError = $e->getMessage();
    $pageTitle  = 'Invalid Request';
    $content    = function () use ($e) {
        echo '<div class="empty-state">';
        echo '<div class="icon">&#9888;</div>';
        echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
        echo '<a href="' . BASE_PATH . '?page=dashboard" class="btn btn-primary" style="margin-top:16px;">Go to Dashboard</a>';
        echo '</div>';
    };
}

// ---------------------------------------------------------------------------
// Render
// ---------------------------------------------------------------------------
require __DIR__ . '/../templates/layouts/base.php';
