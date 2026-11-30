<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;

class GeminiClient
{
    public function __construct(private AiBudget $budget) {}

    public function structured(string $instruction, array $input, array $schema): array
    {
        $model = (string) config('ai.chat_model');
        $key = (string) config('ai.key');
        if ($key === '' || !preg_match('/^[a-zA-Z0-9._-]+$/D', $model)) {
            throw new AiFault('service_unavailable', 'Trợ lý chưa được cấu hình đầy đủ.', 503);
        }

        $data = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($data) > 160_000) {
            throw new AiFault('service_unavailable', 'Danh mục tư vấn vượt giới hạn xử lý. Vui lòng liên hệ cửa hàng.', 503);
        }

        $timeout = $this->budget->timeout(min(20, max(2, (int) config('ai.http_timeout', 12))));
        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $key])
                ->connectTimeout(min(4, $timeout))
                ->timeout($timeout)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'systemInstruction' => ['parts' => [['text' => $instruction]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $data]]]],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'responseJsonSchema' => $schema,
                        'maxOutputTokens' => min(4096, max(512, (int) config('ai.max_tokens', 1800))),
                    ],
                ]);
        } catch (ConnectionException) {
            throw new AiFault('service_unavailable', 'Chưa kết nối được dịch vụ tư vấn. Bạn thử lại sau nhé.', 503);
        }

        if (!$response->successful()) {
            // Chỉ ghi mã lỗi. Không ghi thông tin gửi cho nhà cung cấp.
            Log::warning('Gemini generateContent failed', ['http_status' => $response->status()]);
            throw new AiFault('service_unavailable', 'Dịch vụ tư vấn đang gián đoạn. Bạn thử lại sau nhé.', 503);
        }

        $candidate = $response->json('candidates.0');
        $parts = $candidate['content']['parts'] ?? [];
        if (($candidate['finishReason'] ?? null) !== 'STOP' || !is_array($parts)) {
            throw $this->invalidResponse();
        }

        $output = '';
        foreach ($parts as $part) {
            if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                $output .= $part['text'];
            }
        }

        try {
            $json = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->invalidResponse();
        }
        if (!is_array($json) || array_is_list($json)) {
            throw $this->invalidResponse();
        }

        return $json;
    }

    private function invalidResponse(): AiFault
    {
        return new AiFault('service_unavailable', 'Dịch vụ tư vấn trả dữ liệu chưa hợp lệ. Bạn thử lại nhé.', 503);
    }
}