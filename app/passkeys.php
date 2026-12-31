<?php
declare(strict_types=1);

use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

defined('IMAGE_ANALYTICS') || exit;

function handle_passkey(PDO $db, array $config, string $rpId, ?string $generation): never
{
    require dirname(__DIR__) . '/vendor/autoload.php';
    header('Content-Type: application/json; charset=UTF-8');

    try {
        $raw = file_get_contents('php://input', false, null, 0, 65_537);
        if (strlen($raw) > 65_536) {
            stop(403);
        }
        $input = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            stop(403);
        }
        $serializer = (new WebauthnSerializerFactory(AttestationStatementSupportManager::create()))->create();
        $setupHash = $config['setup_hash'];
        $enrolling = $generation === null;

        if (($input['step'] ?? '') === 'begin') {
            unset($_SESSION['ceremony']);
            if ($enrolling) {
                $token = $input['token'] ?? '';
                if (!preg_match('/\A[0-9a-f]{64}\z/D', $setupHash)
                    || !is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/D', $token)
                    || !hash_equals($setupHash, hash('sha256', $token))) {
                    stop(403);
                }
                $options = PublicKeyCredentialCreationOptions::create(
                    PublicKeyCredentialRpEntity::create('Image Analytics', $rpId),
                    PublicKeyCredentialUserEntity::create('admin', random_bytes(32), 'Administrator'),
                    random_bytes(32),
                    [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
                    AuthenticatorSelectionCriteria::create(userVerification: 'required', residentKey: 'required'),
                    attestation: 'none',
                    timeout: 120_000,
                );
            } else {
                $row = $db->query('SELECT credential FROM admin_passkey WHERE singleton = 1')->fetchColumn();
                if (!$row) {
                    stop(403);
                }
                $record = $serializer->deserialize($row, CredentialRecord::class, 'json');
                $options = PublicKeyCredentialRequestOptions::create(
                    random_bytes(32),
                    $rpId,
                    [$record->getPublicKeyCredentialDescriptor()],
                    userVerification: 'required',
                    timeout: 120_000,
                );
            }
            $json = $serializer->serialize($options, 'json');
            $_SESSION['ceremony'] = [
                'expires' => time() + 180,
                'generation' => $generation,
                'setup_hash' => $enrolling ? $setupHash : null,
                'options' => $json,
            ];
            echo $json;
            exit;
        }

        if (($input['step'] ?? '') !== 'finish') {
            stop(403);
        }
        $ceremony = $_SESSION['ceremony'] ?? null;
        unset($_SESSION['ceremony']);
        if (!$ceremony || $ceremony['expires'] < time() || $ceremony['generation'] !== $generation
            || ($enrolling && !hash_equals($ceremony['setup_hash'], $setupHash))
            || !is_array($input['credential'] ?? null)) {
            stop(403);
        }
        $credential = $serializer->deserialize(
            json_encode($input['credential'], JSON_THROW_ON_ERROR), PublicKeyCredential::class, 'json'
        );
        $response = $credential->response;
        $origin = $config['origin'];
        if ($response->clientDataJSON->origin !== $origin || $response->clientDataJSON->crossOrigin
            || $response->clientDataJSON->topOrigin !== null) {
            stop(403);
        }

        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$origin]);
        if ($enrolling && $response instanceof AuthenticatorAttestationResponse) {
            $options = $serializer->deserialize($ceremony['options'], PublicKeyCredentialCreationOptions::class, 'json');
            $validator = AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());
            $record = $validator->check($response, $options, $rpId);
            if (!hash_equals($record->publicKeyCredentialId, $credential->rawId)) {
                stop(403);
            }
            $generation = bin2hex(random_bytes(16));
            $insert = $db->prepare('INSERT INTO admin_passkey (singleton, generation, credential) VALUES (1, ?, ?)');
            $insert->execute([$generation, $serializer->serialize($record, 'json')]);
        } elseif (!$enrolling && $response instanceof AuthenticatorAssertionResponse) {
            $db->beginTransaction();
            $row = $db->query('SELECT generation, credential FROM admin_passkey WHERE singleton = 1 FOR UPDATE')
                ->fetch(PDO::FETCH_ASSOC);
            if (!$row || !hash_equals($generation, $row['generation'])) {
                $db->rollBack();
                stop(403);
            }
            $record = $serializer->deserialize($row['credential'], CredentialRecord::class, 'json');
            if (!hash_equals($record->publicKeyCredentialId, $credential->rawId)) {
                $db->rollBack();
                stop(403);
            }
            $options = $serializer->deserialize($ceremony['options'], PublicKeyCredentialRequestOptions::class, 'json');
            $validator = AuthenticatorAssertionResponseValidator::create($factory->requestCeremony());
            $record = $validator->check($record, $response, $options, $rpId, $record->userHandle);
            $update = $db->prepare('UPDATE admin_passkey SET credential = ? WHERE singleton = 1');
            $update->execute([$serializer->serialize($record, 'json')]);
            $db->commit();
        } else {
            stop(403);
        }
    } catch (PDOException $error) {
        // A concurrent first enrollment can win the database's singleton insert.
        if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
            stop(403);
        }
        throw $error;
    } catch (Exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        stop(403);
    }

    if (!session_regenerate_id(true)) {
        stop(500);
    }
    $_SESSION = [
        'csrf' => bin2hex(random_bytes(32)),
        'generation' => $generation,
        'signed_in' => time(),
        'active' => time(),
    ];
    echo '{"ok":true}';
    exit;
}
