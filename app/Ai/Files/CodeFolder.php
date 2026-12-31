<?php

namespace App\Ai\Files;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The code of an app in a folder of the panel. The names in it were chosen by strangers: nothing
 * outside the folder is reached, links are not followed, and only text is given.
 */
class CodeFolder
{
    /** Other people's code. It is large, and rarely the cause. */
    private const SKIPPED = ['node_modules', 'vendor', '.git'];

    private const MOST_FILES = 50_000;

    private const BIGGEST_FILE = 1_000_000;

    /**
     * @param  string  $about  which version of the code this is
     */
    public function __construct(private readonly string $root, public readonly string $about) {}

    /**
     * The files below a folder, by their path from the top.
     *
     * @return list<string>
     */
    public function files(string $folder = ''): array
    {
        $from = $this->at($folder);

        if (! is_dir($from)) {
            throw new FilesProblem('There is no such folder.');
        }

        $all = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $f) => ! $f->isLink() && ! ($f->isDir() && in_array($f->getFilename(), self::SKIPPED, true)),
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        $files = [];

        foreach ($all as $file) {
            if ($file->isFile()) {
                $files[] = substr($file->getPathname(), strlen($this->root) + 1);
            }

            if (count($files) >= self::MOST_FILES) {
                break;
            }
        }

        sort($files);

        return $files;
    }

    public function read(string $file): string
    {
        $path = $this->at($file);

        if (NeverRead::has($file)) {
            throw new FilesProblem('This file is made to hold secrets, so it is never read.');
        }

        if (! is_file($path)) {
            throw new FilesProblem(is_dir($path) ? 'This is a folder. Use list_code.' : 'There is no such file.');
        }

        if (filesize($path) > self::BIGGEST_FILE) {
            throw new FilesProblem('This file is too large to read.');
        }

        $content = (string) file_get_contents($path);

        if (str_contains(substr($content, 0, 8000), "\0")) {
            throw new FilesProblem('This is not a text file.');
        }

        return $content;
    }

    /** The place of a file or folder on this server, or a problem when it would be outside. */
    private function at(string $path): string
    {
        $parts = array_values(array_filter(explode('/', $path), fn (string $p) => $p !== '' && $p !== '.'));

        if (strlen($path) > 1024 || in_array('..', $parts, true) || preg_match('/[\x00\\\\]/', $path) === 1) {
            throw new FilesProblem('This is not a path in the code.');
        }

        $at = $this->root;

        foreach ($parts as $part) {
            $at .= '/'.$part;

            if (is_link($at)) {
                throw new FilesProblem('This is a link, and links are not followed.');
            }
        }

        return $at;
    }
}
