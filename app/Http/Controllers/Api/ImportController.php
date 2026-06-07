<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportJob;
use App\Jobs\ProcessImportJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use Illuminate\Http\JsonResponse;

class ImportController extends Controller
{
    public function index(Request $request)
    {
        return ImportJob::where('user_id', $request->user()->id)
            ->latest()
            ->paginate($request->get('per_page', 10));
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|file|mimes:csv,txt']);

        $file = $request->file('file');
        $hash = md5_file($file->getRealPath());

        // Idempotency: Check if an identical file is currently processing for this account
        $existing = ImportJob::where('account_id', $request->user()->account_id)
            ->where('file_hash', $hash)
            ->whereIn('status', ['pending', 'processing'])
            ->first();

        if ($existing) {
            return response()->json(['message' => 'File is already being processed'], 409);
        }

        $path = $file->store('imports');
        $csv = Reader::createFromPath(Storage::path($path), 'r');
        $csv->setHeaderOffset(0);

        $importJob = ImportJob::create([
            'account_id' => $request->user()->account_id,
            'user_id' => $request->user()->id,
            'filename' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_hash' => $hash,
            'total_rows' => count($csv),
            'status' => 'pending',
        ]);

        ProcessImportJob::dispatch($importJob);

        return response()->json(['data' => $importJob], 201);
    }

    public function show(ImportJob $importJob): JsonResponse
    {
        return response()->json([
            'data' => array_merge($importJob->toArray(), [
                'progress_pct' => $importJob->progress_pct,
                'estimated_remaining_sec' => $importJob->estimated_remaining_sec,
                'errors' => $importJob->errors()->limit(5)->get(['row_number as row', 'error_message as message'])
            ])
        ]);
    }

    public function errors(ImportJob $importJob)
    {
        return $importJob->errors()->paginate(20);
    }

    public function cancel(ImportJob $importJob): JsonResponse
    {
        if (in_array($importJob->status, ['completed', 'failed'])) {
            return response()->json(['message' => 'Cannot cancel finished job'], 400);
        }

        $importJob->update(['status' => 'cancelled']);
        return response()->json(['message' => 'Import cancelled']);
    }

    public function errorCsv(ImportJob $importJob)
    {
        $errors = $importJob->errors()->get();
        
        $callback = function() use ($errors) {
            $file = fopen('php://output', 'w');
            if ($errors->isNotEmpty()) {
                $rowData = $errors->first()->row_data ?: [];
                $headers = array_keys($rowData);
                $headers[] = 'error';
                fputcsv($file, $headers);
            }

            foreach ($errors as $error) {
                $row = $error->row_data ?: [];
                $row[] = $error->error_message;
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            "Content-Type" => "text/csv",
            "Content-Disposition" => "attachment; filename=\"import_errors_{$importJob->id}.csv\"",
        ]);
    }
}