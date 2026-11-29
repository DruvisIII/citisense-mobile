<?php

declare(strict_types=1);

// ============================================================
// CITISENSE AI MODEL (Roboflow hosted inference)
// ------------------------------------------------------------
// The CitiSense detection model (YOLO11n trained in Google Colab,
// classes: pothole, waste accumulation, garbage) is hosted on
// Roboflow in the workspace below, as version 4 of its project.
// The private API key is read from the ROBOFLOW_API_KEY environment
// variable and is never stored in this repository.
// ============================================================

const ROBOFLOW_WORKSPACE = 'jannahs-workspace-citisense';
const ROBOFLOW_MODEL_ID = 'citisense-mjkzo/4';
const ROBOFLOW_MODEL_URL = 'https://serverless.roboflow.com/' . ROBOFLOW_MODEL_ID;

class RoboflowWorkflowException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}

/**
 * Run the CitiSense model on image bytes.
 *
 * Returns the result in the same shape the callers have always read:
 * ['predictions' => ['predictions' => [ {class, confidence, x, y, ...}, ... ],
 *                    'image' => {width, height}]]
 *
 * @return array<string, mixed>
 */
function runRoboflowWorkflowImage(string $imageBytes): array
{
    $apiKey = getenv('ROBOFLOW_API_KEY');
    if ($apiKey === false || trim($apiKey) === '') {
        throw new RoboflowWorkflowException('ROBOFLOW_API_KEY is not configured.');
    }
    if ($imageBytes === '') {
        throw new InvalidArgumentException('Image data cannot be empty.');
    }

    // The hosted model takes the image as a base64 request body.
    $payload = base64_encode($imageBytes);

    $maxRetries = 2;
    $retryDelays = [1, 2];
    $retryableStatuses = [408, 429, 500, 502, 503, 504];

    for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
        $curl = curl_init(ROBOFLOW_MODEL_URL);
        if ($curl === false) {
            throw new RoboflowWorkflowException('Unable to initialize the Roboflow request.');
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
        ]);

        $body = curl_exec($curl);
        $curlError = curl_error($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($body !== false && $httpStatus >= 200 && $httpStatus < 300) {
            try {
                $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RoboflowWorkflowException('Roboflow returned invalid JSON.', $httpStatus);
            }

            if (!is_array($response) || !isset($response['predictions']) || !is_array($response['predictions'])) {
                throw new RoboflowWorkflowException('Roboflow response did not contain predictions for the uploaded image.', $httpStatus);
            }

            return ['predictions' => $response];
        }

        $retryable = $body === false || in_array($httpStatus, $retryableStatuses, true);
        if (!$retryable || $attempt === $maxRetries) {
            $message = $body === false
                ? 'Could not connect to Roboflow: ' . $curlError
                : 'Roboflow model request failed with HTTP ' . $httpStatus . '.';
            throw new RoboflowWorkflowException($message, $httpStatus ?: null);
        }

        sleep($retryDelays[$attempt]);
    }

    throw new RoboflowWorkflowException('Roboflow model request failed.');
}
