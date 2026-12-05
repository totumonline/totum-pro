<?php
/**
 * Created by PhpStorm.
 * User: tatiana
 * Date: 20.02.18
 * Time: 13:51
 */

namespace totum\fieldTypes;

use totum\common\Auth;
use totum\common\criticalErrorException;
use totum\common\errorException;
use totum\common\Field;
use totum\common\Lang\RU;
use totum\common\OnlyOfficeConnector;
use totum\common\sql\Sql;
use totum\config\Conf;
use totum\models\CalcsTableCycleVersion;

class File extends Field
{
    protected static $transactionCommits = [];
    public const DOC_PREVIEW_POSTFIX = '!docpreview!.pdf';

    protected static function checkAndConvertHeif(Conf $Config, string &$name, string $tmpFileName)
    {
        if ($Config->isHeifConvert() && preg_match('/\.heic$/i', $name)) {
            $_fileName = $Config->getTmpDir().$tmpFileName;
            $_jpgFileName = $Config->getTmpDir().$tmpFileName . '.jpg';

            shell_exec("convert {$_fileName} -auto-orient {$_jpgFileName} && mv $_jpgFileName {$_fileName}");
            unset($_jpgFileName);

            $name = substr($name, 0, -4).'jpg';
            static::checkAndCreateThumb($Config->getTmpDir().$tmpFileName, $name, $Config);

            return true;
        }
    }

    public function addViewValues($viewType, array &$valArray, $row, $tbl = [])
    {
        parent::addViewValues($viewType, $valArray, $row, $tbl);
        switch ($viewType) {
            case 'web':
                if (!empty($valArray['e'])) {
                    $valArray['v'] = [];
                }
                break;
            case 'csv':
                throw new errorException($this->translate('Export via csv is not available for [[%s]] field.', 'file'));
            case 'print':
                $func = function ($array) use (&$func) {
                    if (!$array) {
                        return '';
                    }
                    $v = $array[0];
                    return '<div><span>' . htmlspecialchars($v['name']) . '</span><span>' . number_format(
                            $v['size'] / 1024,
                            0,
                            ',',
                            ' '
                        ) . 'Kb</span></div>' . $func(array_slice($array, 1));
                };
                $valArray['v'] = $func($valArray['v']);
                break;
        }
    }

    public function getValueFromCsv($val)
    {
        throw new errorException($this->translate('Import from csv is not available for [[%s]] field.', 'file'));

        //return $val = json_decode(base64_decode($val), true);
    }


    public static function deleteFilesOnCommit($deleteFiles, Conf $Config, $fileData = false)
    {
        if ($deleteFiles) {
            $Config->getSql()->addOnCommit(function () use ($deleteFiles, $Config, $fileData) {
                foreach ($deleteFiles as $file) {
                    if ($file = ($file['file'] ?? null)) {
                        static::deleteFile(static::getFilePath($file, $Config, $fileData));
                    }
                }
            });
        }
    }

    protected static function deleteFile($fullFileName)
    {
        if (is_file($fullFileName)) {
            unlink($fullFileName);
        }
        if (is_file($preview = $fullFileName . '_thumb.jpg')) {
            unlink($preview);
        }
        if (is_file($preview = $fullFileName . File::DOC_PREVIEW_POSTFIX)) {
            unlink($preview);
        }
    }

    public static function getFilePath($file_name, Conf $Config, array|bool|null $fileData = null): string
    {
        if (str_contains($file_name, '/')) {
            return $Config->getSecureFilesDir() . $file_name;
        }
        if (is_null($fileData)) {
            if (file_exists($Config->getFilesDir() . $file_name) || !file_exists($Config->getSecureFilesDir() . $file_name)) {
                return $Config->getFilesDir() . $file_name;
            }
            return $Config->getSecureFilesDir() . $file_name;
        }
        if (($fileData === true) || ($fileData['secureFile'] ?? false)) {
            return $Config->getSecureFilesDir() . $file_name;
        }
        return $Config->getFilesDir() . $file_name;
    }

    public function addXmlExport(\SimpleXMLElement $simpleXMLElement, $fVar)
    {
        $paramInXml = $simpleXMLElement->addChild($this->data['name']);
        foreach ($fVar['v'] ?? [] as $file) {
            $value = $paramInXml->addChild('value', $file['file']);
            $value->addAttribute('title', $file['name']);
            $value->addAttribute('size', $file['size']);
            $value->addAttribute('ext', $file['ext']);
        }
    }

    public static function isImage($name): bool|string
    {
        if (in_array(
            $ext = preg_replace('/^.*\.([a-z0-9]{2,5})$/', '$1', strtolower($name)),
            ['jpg', 'jpeg', 'png', 'gif', 'webp']
        )) {
            return $ext;
        }
        return false;
    }

    protected static function getThumb($tmpFileName, $ext, Conf $Config): \GdImage|bool
    {
        $source = match ($ext) {
            'png' => @imagecreatefrompng($tmpFileName),
            'gif' => @imagecreatefromgif($tmpFileName),
            'webp' => @imagecreatefromwebp($tmpFileName),
            default => @imagecreatefromjpeg($tmpFileName)
        };

        if (!$source) {
            throw new \Exception($Config->getLangObj()->translate('Wrong format file'));
        }

        // получение нового размера
        list($width, $height) = getimagesize($tmpFileName);

        $newwidth = 290;
        $newheight = (int)($height * $newwidth / $width);


        $thumb = imagecreatetruecolor($newwidth, $newheight);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));

        if ($newwidth > $width && $newheight > $height) {
            if ($height < 100) {
                $newheight = 100;
            } else {
                $newheight = $height + 10;
            }

            $thumb = imagecreatetruecolor($newwidth, $newheight);
            imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));

            imagecopyresampled(
                $thumb,
                $source,
                round(($newwidth - $width) / 2),
                round(($newheight - $height) / 2),
                0,
                0,
                $width,
                $height,
                $width,
                $height
            );
        } else {
            imagecopyresampled($thumb, $source, 0, 0, 0, 0, $newwidth, $newheight, $width, $height);
        }
        return $thumb;
    }

    protected static function checkAndCreateThumb($tmpFileName, $name, Conf $Config)
    {
        if ($ext = static::isImage($name)) {
            $thumbName = static::getTmpThumbName($tmpFileName);
            $thumb = static::getThumb($tmpFileName, $ext, $Config);
            imagejpeg($thumb, $thumbName, 100);
        }
    }

    public static function getTmpThumbName($tmpFileName)
    {
        return $tmpFileName . '_thumb.jpg';
    }

    /*TODO переделать на использование входящего контекста*/
    public static function fileUpload($userId, Conf $Config)
    {
        $tmpFileName = tempnam($Config->getTmpDir(), $Config->getSchema() . '.' . $userId . '.');
        if (!$tmpFileName) {
            errorException::criticalException('Can\'t create tmpfile in ' . $Config->getTmpDir(), $Config);
        }
        if ($_FILES['file']) {
            if (filesize($_FILES['file']['tmp_name']) > Conf::$MaxFileSizeMb * 1024 * 1024) {
                return ['error' => $Config->getLangObj()->translate('File > ') . Conf::$MaxFileSizeMb . ' Mb'];
            }

            if (copy($_FILES['file']['tmp_name'], $tmpFileName)) {
                static::prepareTmpFile($tmpFileName, $_FILES['file']['name'], $Config);
                return ['fname' => preg_replace('`^.*/([^/]+)$`', '$1', $tmpFileName)];
            }
        }
        return ['error' => $Config->getLangObj()->translate('File not received. May be too big.')];
    }

    /**
     * Uploaded tmp file like fileUpload: the extension of an image follows its mime, the preview of an image is created
     */
    protected static function prepareTmpFile(string $tmpFileName, string &$name, Conf $Config): void
    {
        $mime = trim((string)shell_exec('file -b --mime-type ' . escapeshellarg($tmpFileName)));

        if (preg_match('/^image\//', $mime)) {
            $mimeExt = preg_replace('/^.*\/([a-z0-9]{1,10})$/', '$1', strtolower($mime));
            $name = preg_replace("/.[^.]+$/i", '.' . $mimeExt, $name);
        }

        static::checkAndCreateThumb($tmpFileName, $name, $Config);
    }

    /**
     * Tmp file of the user from a file or a string (agent interface): like fileUpload, the value of the field gets it as {name, tmpfile}
     * @return string name of the tmp file (tmpfile)
     */
    public static function createUserTmpFile(Conf $Config, $userId, string &$name, ?string $sourceFile, ?string $content = null): string
    {
        $tmpFileName = tempnam($Config->getTmpDir(), $Config->getSchema() . '.' . $userId . '.');
        if (!$tmpFileName) {
            errorException::criticalException('Can\'t create tmpfile in ' . $Config->getTmpDir(), $Config);
        }
        if (is_null($sourceFile) ? file_put_contents($tmpFileName, (string)$content) === false : !copy($sourceFile, $tmpFileName)) {
            throw new errorException($Config->getLangObj()->translate('Failed to copy a temporary file.'));
        }
        static::prepareTmpFile($tmpFileName, $name, $Config);
        return preg_replace('`^.*/([^/]+)$`', '$1', $tmpFileName);
    }

    public function getLogValue($val, $row, $tbl = [])
    {
        $files = '';
        foreach ($val ?? [] as $file) {
            if ($files) {
                $files .= ', ';
            }
            $fsize = number_format($file['size'] / 1024, 0, ',', ' ');
            $files .= $file['name'] . " ($fsize Kb)";
        }
        return $files;
    }

    public function checkFileByField($fileName, $id = null)
    {
        if (!str_starts_with(preg_replace('~^.*?([^/]+$)~', '$1', $fileName),
            $this->_getFprefix($id))) {
            throw new errorException('Wrong file path');
        }
    }

    /**
     * ext of a file coming now gets into its name on the disk and into the codes of solutions: only [a-z0-9]{1,10}, not executable
     */
    protected function checkExt(mixed $ext): string
    {
        if (!is_string($ext) || !preg_match('/^[a-z0-9]{1,10}\z/', $ext)) {
            throw new criticalErrorException($this->translate('The file must have an extension.'));
        }
        if (in_array($ext, ['php', 'phtml'], true)) {
            throw new criticalErrorException($this->translate('Restricted to add executable files to the server.'));
        }
        return $ext;
    }

    protected function _getFprefix($rowId = null): string
    {
        return $this->table->getTableRow()['id'] . '_' //Таблица
            . ($this->table->getTableRow()['type'] === 'calcs' ? $this->table->getCycle()->getId() . '_' : '') //цикл
            . ($rowId ? $rowId . '_' : '') //Строка
            . ($this->data['name']) //Поле
            . ($this->table->getTableRow()['type'] === 'tmp' ? '!tmp!' : '');
    }

    public function filterDuplicatedFiled($files, $rowId = null): array
    {
        $prefix = $this->_getFprefix($rowId);
        $filteredFiles = [];
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_array($file) && key_exists('file', $file) && is_string($file['file'])) {
                    if (str_starts_with($file['file'], $prefix)) {
                        $filteredFiles[] = $file;
                    }
                }
            }
        }
        return $filteredFiles;
    }

    /**
     * A value from the client (any channel but inner) keeps only the files the field already has, with their ext:
     * a file of another field gets here only from the server — codes, duplication of a row (channel inner),
     * the values the server keeps for the insert form (channel webInsertRow)
     */
    protected function checkClientFiles(mixed $val, mixed $serverVal): mixed
    {
        $serverFiles = [];
        foreach (is_array($serverVal) ? $serverVal : [] as $file) {
            if (is_array($file) && is_string($file['file'] ?? null)) {
                $serverFiles[$file['file']] = $file;
            }
        }
        $check = function ($file) use ($serverFiles) {
            if (is_array($file) && !empty($file['file'])) {
                if (!is_string($file['file']) || !key_exists($file['file'], $serverFiles)) {
                    throw new criticalErrorException($this->translate('The data format is not correct for the File field.'));
                }
                $file['ext'] = $serverFiles[$file['file']]['ext'] ?? '';
            }
            return $file;
        };

        if (is_object($val)) {
            if (property_exists($val, 'val')) {
                $val->val = $check($val->val);
            }
        } elseif (is_array($val)) {
            $val = array_map($check, $val);
        }
        return $val;
    }

    public function add($channel, $inNewVal, $row = [], $oldTbl = [], $tbl = [], $isCheck = false, $vars = [])
    {
        if (!in_array($channel, ['inner', 'webInsertRow'], true)) {
            $inNewVal = $this->checkClientFiles($inNewVal,
                $this->table->getInsertRowSetData()[$this->data['name']] ?? null);
        }
        return parent::add($channel, $inNewVal, $row, $oldTbl, $tbl, $isCheck, $vars);
    }

    public function modify($channel, $changeFlag, $newVal, $oldRow, $row = [], $oldTbl = [], $tbl = [], $isCheck = false)
    {
        if ($channel !== 'inner' && $changeFlag == static::CHANGED_FLAGS['changed']) {
            $oldFiles = $oldRow[$this->data['name']]['v'] ?? null;
            /*FileVersioned wraps the value with the channel*/
            if (is_object($newVal) && property_exists($newVal, 'value')) {
                $newVal->value = $this->checkClientFiles($newVal->value, $oldFiles);
            } else {
                $newVal = $this->checkClientFiles($newVal, $oldFiles);
            }
        }
        return parent::modify($channel, $changeFlag, $newVal, $oldRow, $row, $oldTbl, $tbl, $isCheck);
    }

    protected function modifyValue($modifyVal, $oldVal, $isCheck, $row)
    {
        if (is_object($modifyVal) && empty($this->data['multiple'])) {
            throw new errorException($this->translate('Operation [[%s]] over not mupliple select is not supported.',
                $modifyVal->sign));
        }


        if (!$isCheck) {
            $deletedFiles = [];
            if (is_object($modifyVal)) {
                if (empty($oldVal) || !is_array($oldVal)) {
                    $oldVal = array();
                }
                $modifyVal = match ($modifyVal->sign) {
                    '+' => array_merge($oldVal, [$modifyVal->val]),
                    default => throw new errorException($this->translate('Operation [[%s]] over files is not supported.',
                        $modifyVal->sign)),
                };
            } elseif (!empty($oldVal) && is_array($oldVal)) {
                foreach ($oldVal as $fOld) {
                    foreach ($modifyVal as $file) {
                        if (is_array($fOld) && $fOld['file'] === ($file['file'] ?? null)) {
                            continue 2;
                        }
                    }
                    if (is_array($fOld) && str_starts_with(preg_replace('~^.*?([^/]+$)~', '$1', $fOld['file'] ?? ''),
                            $this->_getFprefix($row['id'] ?? null))) {
                        $deletedFiles[] = $fOld;
                    }
                }
            }


            if ($deletedFiles) {
                static::deleteFilesOnCommit($deletedFiles,
                    $this->table->getTotum()->getConfig(),
                    $this->data);
            }

        }
        return $modifyVal;
    }


    protected function checkValByType(&$val, $row, $isCheck = false)
    {
        if (is_null($val) || $val === '' || $val === []) {
            return [];
        }

        if (!is_array($val)) {
            throw new criticalErrorException($this->translate('The data format is not correct for the File field.'));
        }

        $createTmpFile = function ($fileString, &$file) {
            $ftmpname = tempnam(
                $this->table->getTotum()->getConfig()->getTmpDir(),
                $this->table->getTotum()->getConfig()->getSchema() . '.' . $this->table->getUser()->getId() . '.'
            );
            file_put_contents($ftmpname, $fileString);

            if (!empty($file['gz'])) {
                shell_exec("gzip $ftmpname");
                $ftmpname .= '.gz';
                unset($file['gz']);
                $file['name'] .= '.gz';
            }
            $file['size'] = filesize($ftmpname);
            $file['tmpfile'] = preg_replace('`^.*/([^/]+)$`', '$1', $ftmpname);

            static::checkAndCreateThumb($ftmpname, $file['name'], $this->table->getTotum()->getConfig());
        };

        /*Добавление через filestring и filestringbase64 */
        foreach ($val as &$file) {
            if (!empty($file['filestring'])) {
                $createTmpFile($file['filestring'], $file);
                unset($file['filestring']);
            } elseif (!empty($file['filestringbase64'])) {
                $createTmpFile(base64_decode($file['filestringbase64']), $file);
                unset($file['filestringbase64']);
            } elseif (empty($file['file']) && empty($file['tmpfile'])) {
                throw new errorException($this->translate('The data format is not correct for the File field.'));
            }

            if(empty($file['file']) && !empty($file['tmpfile'])){
                static::checkAndConvertHeif($this->table->getTotum()->getConfig(), $file['name'], $file['tmpfile']);
            }
        }
        unset($file);
        /*----------------*/

        if (!$isCheck && ($this->data['category'] !== 'column' || $row['id'] ?? null)) {
            $fPrefix = $this->_getFprefix($row['id'] ?? null);

            $folder = '';
            if (!empty($this->data['customFileFolder'])) {
                $folder = $this->data['customFileFolder'] . '/';

                if (!empty($this->data['fileIdDivider']) && !empty($row['id'])) {
                    $folder_id = ($row['id'] - ($row['id'] % $this->data['fileIdDivider'])) / $this->data['fileIdDivider'];
                    $folder_id = str_pad($folder_id, 7, "0", STR_PAD_LEFT);
                    $folder .= $folder_id . '/';
                    unset($folder_id);
                }
            }

            if ($folder) {
                if (!is_dir($dir = $this->table->getTotum()->getConfig()->getSecureFilesDir() . $folder)) {
                    mkdir($dir, 0755, true);
                }
            }

            $funcGetFname = function ($ext) use ($fPrefix, $folder) {
                $fnum = 0;

                do {
                    $unlinked = false;

                    $fname = static::getFilePath(
                        $folder
                        . $fPrefix
                        . ($fnum ? '_' . $fnum : '') //Номер
                        . (!empty($this->data['nameWithHash']) ? '_' . md5(microtime(1) . $this->data['name']) : '') //хэш
                        . '.' . $ext,
                        $this->table->getTotum()->getConfig(),
                        $this->data
                    );
                    if (!$this->data['multiple'] && $this->table->getTableRow()['type'] !== 'tmp') {
                        break;
                    }

                    ++$fnum;

                    if (is_file($fname) &&
                        (
                            (filesize($fname) === 0 && filemtime($fname) < time() - 10 * 60)
                            || ($this->table->getTableRow()['type'] === 'tmp' && filemtime($fname) < time() - 24 * 60 * 60)
                        )

                    ) {
                        if (unlink($fname)) {
                            $fnum--;
                        }
                        $unlinked = true;
                    }
                } while ($unlinked || (!@fopen($fname, 'x') && $fnum < 1030));


                if ($fnum === 1030) {
                    die($this->translate('File name search error.'));
                }
                return $fname;
            };

            $vals = [];
            foreach ($val as $file) {
                $fl = [];
                if (!is_array($file) || !array_key_exists('name', $file)) {
                    throw new criticalErrorException($this->translate('The data format is not correct for the File field.'));
                }




                if (!empty($file['tmpfile'])) {
                    if (!is_file($ftmpname = $this->table->getTotum()->getConfig()->getTmpDir() . $file['tmpfile'])) {
                        die('{"error":"Временный файл не найден"}');
                    }

                    $file['mime'] = trim((string)shell_exec('file -b --mime-type ' . escapeshellarg($ftmpname)));

                    $file['ext'] = preg_replace('/^.*\.([a-z0-9]{1,10})$/', '$1', strtolower($file['name']));

                    if(preg_match('/^image\//', $file['mime'])){
                        $mimeExt = preg_replace('/^.*\/([a-z0-9]{1,10})$/', '$1', strtolower($file['mime']));
                        $file['ext'] = $mimeExt;
                        $file['name']=preg_replace("/.[^.]+$/i", '.'.$mimeExt, $file['name']);
                    }


                    $file['ext'] = $this->checkExt($file['ext']);

                    if ($file['ext'] === 'jpeg') {
                        $file['ext'] = 'jpg';
                    }

                    $fname = $funcGetFname($file['ext']);

                    static::$transactionCommits[$fname] = $ftmpname;

                    $this->table->getTotum()->getConfig()->getSql()->addOnCommit(function () use ($ftmpname, $fname, &$fl) {
                        if (!copy($ftmpname, $fname)) {
                            die(json_encode(['error' => $this->translate('Failed to copy a temporary file.')]));
                        }
                        $OnlyOfficeConnector = OnlyOfficeConnector::init($this->table->getTotum()->getConfig());
                        if ($OnlyOfficeConnector->isSwithedOn()) {
                            $OnlyOfficeConnector->checkFileHashes($fname, $fl['file']);
                        }

                        if (is_file($ftmpname . '_thumb.jpg')) {
                            if (!copy($ftmpname . '_thumb.jpg', $fname . '_thumb.jpg')) {
                                die(json_encode(['error' => $this->translate('Failed to copy preview.')],
                                    JSON_UNESCAPED_UNICODE));
                            }
                        } elseif (is_file($fname . File::DOC_PREVIEW_POSTFIX)) {
                            unlink($fname . File::DOC_PREVIEW_POSTFIX);
                        }
                        unset(static::$transactionCommits[$fname]);
                    });

                    $fl['size'] = filesize($ftmpname);
                    $fl['ext'] = $file['ext'];
                    $fl['mime'] = $file['mime'];
                    $fl['file'] = $folder ? preg_replace('~.*?/(' . preg_quote($folder, '~') . '[^/]+$)~',
                        '$1',
                        $fname) : preg_replace('/^.*\/([^\/]+)$/', '$1', $fname);



                } elseif (!empty($file['file'])) {
                    $filepath = static::getFilePath($file['file'],
                        $this->table->getTotum()->getConfig(),
                        $this->data);
                    $fl['file'] = $file['file'];

                    if (key_exists($filepath, static::$transactionCommits)) ; elseif (!is_file($filepath)) {
                        if ($isCheck) {
                            throw new errorException($this->translate('Field [[%s]] is not found.', $file['name']));
                        }
                        $file['size'] = 0;
                        $fl['e'] = 'Файл не найден';
                    } else {
                        if (!str_starts_with(preg_replace('~^.*?([^/]+$)~', '$1', $file['file'] ?? ''),
                                $fPrefix) && !empty($this->data['fileDuplicateOnCopy'])) {
                            $fname = $funcGetFname($file['ext']);

                            $otherfname = static::getFilePath($file['file'],
                                $this->table->getTotum()->getConfig(),
                                $this->data);

                            static::$transactionCommits[$fname] = $otherfname;

                            $this->table->getTotum()->getConfig()->getSql()->addOnCommit(function () use ($otherfname, $fname) {
                                if (!copy($otherfname, $fname)) {
                                    die(json_encode(['error' => $this->translate('Error copying a file to the storage folder.')],
                                        JSON_UNESCAPED_UNICODE));
                                }
                                if (is_file($otherfname . '_thumb.jpg')) {
                                    copy($otherfname . '_thumb.jpg', $fname . '_thumb.jpg');
                                } elseif (is_file($fname . File::DOC_PREVIEW_POSTFIX)) {
                                    unlink($fname . File::DOC_PREVIEW_POSTFIX);
                                }
                                unset(static::$transactionCommits[$fname]);
                            });
                            $fl['file'] = $folder ? preg_replace('~.*?/(' . preg_quote($folder, '~') . '[^/]+$)~',
                                '$1',
                                $fname) : preg_replace('/^.*\/([^\/]+)$/', '$1', $fname);
                        }
                        if (!$file['size']) {
                            $file['size'] = filesize($filepath);
                        }
                    }

                    $fl['size'] = $file['size'];
                    $fl['ext'] = $file['ext'];
                    $fl['mime'] = $file['mime'] ?? null;

                    if(!empty($file['rnd'])){
                        $fl['rnd'] = $file['rnd'];
                    }
                }

                $fl['name'] = $file['name'];

                if(empty($fl['rnd']) && self::isImage($fl['name'])){
                    $characters = 'abcdefghijklmnopqrstuvwxyz0123456789';
                    $charactersLength = strlen($characters);
                    $randomString = '';
                    for ($i = 0; $i < 8; $i++) {
                        $randomString .= $characters[rand(0, $charactersLength - 1)];
                    }

                    $fl['rnd'] = $randomString;
                }
                $vals[] = $fl;
            }
            $val = $vals;
        }
    }

    public static function replaceImageSrcsWithEmbedded(Conf $Config, string $html): string
    {
        return preg_replace_callback(
            '~src\s*=\s*([\'"]?)(?:http(?:s?)://' . $Config->getFullHostName() . ')?/fls/(.*?)\1~',
            function ($matches) use ($Config, &$attachments) {
                if (!empty($matches[2])) {
                    if ($file = File::getContent($matches[2],
                        $Config)) {
                        return 'src="data:image/' . preg_replace('/^.*?\.([^.]+)$/',
                                '$1',
                                $matches[2]) . ';base64,' . base64_encode($file) . '"';
                    }
                }
                return null;
            },
            $html
        );
    }

    /**
     * The name of a file goes up from the folder of the files: a segment ".."
     */
    public static function isPathWithParentDir(mixed $fname): bool
    {
        return is_string($fname) && preg_match('~(?:^|/)\.\.(?:/|$)~', $fname) === 1;
    }

    public static function getContent($fname, Conf $Config, $withMime = false, bool|null $isSecure = false): bool|string|null|array
    {
        if (static::isPathWithParentDir($fname)) {
            return null;
        }
        $filepath = static::getFilePath($fname, $Config, fileData: $isSecure ? true : null);
        if (key_exists($filepath, static::$transactionCommits)) {
            $filepath = static::$transactionCommits[$filepath];
        }
        if (!is_file($filepath)) {
            return null;
        }
        $content = file_get_contents($filepath);

        if($content !== false && $withMime){
            $mime = trim(shell_exec("file -b --mime-type {$filepath}"));
            return [$content, $mime];
        }
        return $content;
    }
}
