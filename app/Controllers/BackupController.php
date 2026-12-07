<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Flash;
use App\Core\Request;
use App\Core\Response;
use App\Services\BackupService;

/** Superadmin backup and restore of the panel database, storage and configs. */
final class BackupController extends BaseController
{
    public function index(Request $request): Response
    {
        $service = new BackupService();
        return $this->view('system/backup', [
            'backups'   => $service->list(),
            'backupDir' => $service->backupDirectory(),
            'dbDriver'  => (string) Config::get('database.driver', 'sqlite'),
            'isRoot'    => function_exists('posix_geteuid') && posix_geteuid() === 0,
        ]);
    }

    public function create(Request $request): Response
    {
        try {
            $result = (new BackupService())->create([
                'include_asterisk'   => $request->bool('include_asterisk', true),
                'include_recordings' => $request->bool('include_recordings', false),
            ]);
            Flash::success("Backup created: {$result['name']}");
        } catch (\Throwable $e) {
            Flash::error('Backup failed: ' . $e->getMessage());
        }
        return Response::redirect('/system/backup');
    }

    public function download(Request $request): Response
    {
        $name = $request->str('file');
        try {
            $path = (new BackupService())->pathFor($name);
        } catch (\InvalidArgumentException $e) {
            return Response::text('Invalid backup file.', 400);
        }
        if (!is_file($path)) {
            return Response::text('Backup file not found.', 404);
        }
        return new Response((string) file_get_contents($path), 200, [
            'Content-Type'        => 'application/gzip',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length'      => (string) filesize($path),
        ]);
    }

    public function upload(Request $request): Response
    {
        $file = $request->files('archive');
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Flash::error('Choose a backup archive to upload.');
            return Response::redirect('/system/backup');
        }
        $name = basename((string) ($file['name'] ?? ''));
        try {
            $target = (new BackupService())->pathFor($name);
            if (!is_uploaded_file((string) $file['tmp_name']) || !move_uploaded_file((string) $file['tmp_name'], $target)) {
                throw new \RuntimeException('Unable to store the uploaded archive.');
            }
            chmod($target, 0600);
            Flash::success("Uploaded {$name}.");
        } catch (\Throwable $e) {
            Flash::error('Upload failed: ' . $e->getMessage());
        }
        return Response::redirect('/system/backup');
    }

    public function restore(Request $request): Response
    {
        $name = $request->str('file');
        if ($request->str('confirm') !== $name) {
            Flash::error('Type the backup file name to confirm the restore.');
            return Response::redirect('/system/backup');
        }
        try {
            $result = (new BackupService())->restore($name);
            Flash::success("Restored {$result['restored']}. Safety backup: {$result['pre_restore_backup']}. Sign in again.");
        } catch (\Throwable $e) {
            Flash::error('Restore failed: ' . $e->getMessage());
        }
        return Response::redirect('/system/backup');
    }

    public function delete(Request $request): Response
    {
        try {
            (new BackupService())->delete($request->str('file'));
            Flash::success('Backup deleted.');
        } catch (\Throwable $e) {
            Flash::error('Delete failed: ' . $e->getMessage());
        }
        return Response::redirect('/system/backup');
    }
}
