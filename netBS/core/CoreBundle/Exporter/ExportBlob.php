<?php

namespace NetBS\CoreBundle\Exporter;

use Symfony\Component\HttpFoundation\Request;

class ExportBlob
{
    /**
     * @var string
     */
    protected $key;

    /**
     * @var array
     */
    protected $ids;

    /**
     * @var string
     */
    protected $itemsClass;

    /**
     * @var string
     */
    protected $exporterAlias;

    /**
     * @var int
     */
    protected $configId;

    public function __construct(string $itemsClass, array $ids, string $exporterAlias)
    {
        $this->key              = 'exporter_blob_' . uniqid() . time();
        $this->exporterAlias    = $exporterAlias;
        $this->itemsClass       = $itemsClass;
        $this->ids              = $ids;
    }

    /** The selection posted by post_link_controller.js. */
    public static function fromRequest(Request $request): self
    {
        $data = json_decode($request->request->get('data'), true);

        return new self(base64_decode($data['itemsClass']), $data['selectedIds'], $data['exporterAlias']);
    }

    /**
     * @return string
     */
    public function getKey()
    {
        return $this->key;
    }

    /**
     * @return array
     */
    public function getIds()
    {
        return $this->ids;
    }

    /**
     * @return string
     */
    public function getExporterAlias()
    {
        return $this->exporterAlias;
    }

    /**
     * @return string
     */
    public function getItemsClass()
    {
        return $this->itemsClass;
    }

    /**
     * @param int $configId
     */
    public function setConfigId($configId)
    {
        $this->configId = $configId;
    }

    /**
     * @return int
     */
    public function getConfigId()
    {
        return $this->configId;
    }

    public function __serialize(): array
    {
        return [
            'key'           => $this->key,
            'ids'           => $this->ids,
            'exporterAlias' => $this->exporterAlias,
            'itemsClass'    => $this->itemsClass,
            'configId'      => $this->configId
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->key              = $data['key'];
        $this->ids              = $data['ids'];
        $this->exporterAlias    = $data['exporterAlias'];
        $this->itemsClass       = $data['itemsClass'];
        $this->configId         = $data['configId'];
    }
}