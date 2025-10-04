<?php declare(strict_types=1);

namespace NewsletterSendinblue\Core\Content\Cart;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

class AbandonedCartEntity extends Entity
{
    use EntityIdTrait;

    /**
     * @var string
     */
    protected $email;

    /**
     * @var string|null
     */
    protected $payload;

    /**
     * @return string
     */
    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * @param string $email
     * @return void
     */
    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    /**
     * @return string|null
     */
    public function getPayload(): ?string
    {
        return $this->payload;
    }

    /**
     * @param string|null $payload
     * @return void
     */
    public function setPayload(?string $payload): void
    {
        $this->payload = $payload;
    }
}
