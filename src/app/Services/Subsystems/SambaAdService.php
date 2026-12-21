<?php

namespace App\Services\Subsystems;

use App\Contracts\IdentityProviderInterface;
use App\Contracts\SubsystemConnectionInterface;
use App\Contracts\UsernameAvailabilityInterface;
use App\DTO\SubsystemOperationResult;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Services\TemporaryPasswordGenerator;
use Exception;
use Illuminate\Support\Facades\Log;
use LDAP\Connection;
use RuntimeException;

class SambaAdService extends BaseSubsystemService implements IdentityProviderInterface, SubsystemConnectionInterface, UsernameAvailabilityInterface
{
    private const UAC_NORMAL_ACCOUNT = 512;

    private const UAC_DISABLED_ACCOUNT = 514; // 512 + ACCOUNTDISABLE (2)

    private const UAC_ACCOUNTDISABLE = 2;

    /**
     * Prueba la conexión y autenticación (Bind) con Samba AD.
     */
    public function testConnection(Subsystem $subsystem): SubsystemOperationResult
    {
        $ldap = null;

        try {
            $ldap = $this->connectAndBind($subsystem);

            return SubsystemOperationResult::ok(mensaje: 'Autenticação contra o Samba AD bem-sucedida');
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Busca un usuario por CPF (almacenado en employeeNumber).
     *
     * La búsqueda parte de la raíz del dominio: los usuarios pueden estar
     * repartidos en varias OU (Usuarios, Users, ...).
     */
    public function findByCpf(string $cpf): ?array
    {
        $subsystem = $this->resolveSubsystem();
        $cpfLimpio = $this->limpiarDocumento($cpf);
        $ldap = null;

        try {
            $ldap = $this->connectAndBind($subsystem);
            $baseDn = $this->getBaseDn($subsystem);
            $filter = '(&(objectCategory=person)(objectClass=user)(employeeNumber='.$this->escapeFilter($cpfLimpio).'))';

            $search = @ldap_search($ldap, $baseDn, $filter, ['cn', 'sAMAccountName', 'mail', 'employeeNumber', 'userAccountControl']);
            if (! $search) {
                return null;
            }

            $entries = @ldap_get_entries($ldap, $search);

            if (($entries['count'] ?? 0) === 0) {
                return null;
            }

            $user = $entries[0];

            return [
                'nombre_completo' => $user['cn'][0] ?? null,
                'email_personal' => $user['mail'][0] ?? null,
                'cpf' => $user['employeenumber'][0] ?? $cpfLimpio,
                'usuario' => $user['samaccountname'][0] ?? null,
                'external_account_id' => $user['samaccountname'][0] ?? null,
            ];
        } catch (Exception $e) {
            Log::warning('SambaAD findByCpf falló', ['error' => $e->getMessage()]);

            return null;
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Verifica la existencia de un usuario por userPrincipalName o mail
     * (búsqueda desde la raíz del dominio).
     */
    public function existsByEmail(string $email): bool
    {
        $subsystem = $this->resolveSubsystem();
        $cleanEmail = $this->escapeFilter(trim(strtolower($email)));
        $ldap = null;

        try {
            $ldap = $this->connectAndBind($subsystem);
            $baseDn = $this->getBaseDn($subsystem);
            $filter = "(&(objectCategory=person)(objectClass=user)(|(userPrincipalName={$cleanEmail})(mail={$cleanEmail})))";

            $search = @ldap_search($ldap, $baseDn, $filter, ['dn']);
            if (! $search) {
                return false;
            }

            $entries = @ldap_get_entries($ldap, $search);

            return ($entries['count'] ?? 0) > 0;
        } catch (Exception $e) {
            Log::warning('SambaAD existsByEmail falló', ['error' => $e->getMessage()]);

            return false;
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Busca un usuario de Samba AD por email (mail / userPrincipalName) y
     * devuelve sus datos con el CPF (employeeNumber), para rellenar el que
     * falte en el proveedor de identidad de quien no lo tiene.
     */
    public function findByEmail(string $email): ?array
    {
        $subsystem = $this->resolveSubsystem();
        $cleanEmail = $this->escapeFilter(trim(strtolower($email)));
        $ldap = null;

        try {
            $ldap = $this->connectAndBind($subsystem);
            $baseDn = $this->getBaseDn($subsystem);
            $filter = "(&(objectCategory=person)(objectClass=user)(|(userPrincipalName={$cleanEmail})(mail={$cleanEmail})))";

            $search = @ldap_search($ldap, $baseDn, $filter, ['cn', 'sAMAccountName', 'mail', 'employeeNumber', 'userAccountControl']);
            if (! $search) {
                return null;
            }

            $entries = @ldap_get_entries($ldap, $search);

            if (($entries['count'] ?? 0) === 0) {
                return null;
            }

            $user = $entries[0];

            return [
                'nombre_completo' => $user['cn'][0] ?? null,
                'email_personal' => $user['mail'][0] ?? null,
                'cpf' => $user['employeenumber'][0] ?? null,
                'usuario' => $user['samaccountname'][0] ?? null,
                'external_account_id' => $user['samaccountname'][0] ?? null,
            ];
        } catch (Exception $e) {
            Log::warning('SambaAD findByEmail falló', ['error' => $e->getMessage()]);

            return null;
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * En Samba AD el login es el sAMAccountName y además forma parte del UPN,
     * así que se buscan **los dos**: un sAMAccountName libre con el UPN ya
     * ocupado es justo el caso en el que el alta fallaría.
     *
     * La búsqueda parte de la raíz del dominio porque el sAMAccountName es único
     * en todo el dominio, no por OU.
     *
     * Un fallo de conexión se devuelve como **null** y no como false (ver
     * UsernameAvailabilityInterface): si el directorio está caído, decir "libre"
     * propondría un login que después el propio Samba rechazaría.
     */
    public function loginEnUso(string $login, ?string $empresa, Subsystem $subsystem): ?bool
    {
        $clean = $this->escapeFilter(trim(strtolower($login)));
        $ldap = null;

        try {
            $ldap = $this->connectAndBind($subsystem);
            $baseDn = $this->getBaseDn($subsystem);

            $dominio = $subsystem->api_config['dominio'] ?? null;
            $candidatos = ['samaccountname' => $clean];

            if (! blank($dominio)) {
                $upn = $clean.'@'.strtolower(trim((string) $dominio));
                $candidatos['userprincipalname'] = $this->escapeFilter($upn);
            }

            $clausulas = array_map(
                static fn (string $atributo, string $valor): string => "({$atributo}={$valor})",
                array_keys($candidatos),
                array_values($candidatos),
            );

            $search = @ldap_search($ldap, $baseDn, '(|'.implode('', $clausulas).')', ['dn']);

            if (! $search) {
                // El search devolvió false = error del directorio, no "0 resultados".
                return null;
            }

            $entries = @ldap_get_entries($ldap, $search);

            if ($entries === false) {
                return null;
            }

            return (int) ($entries['count'] ?? 0) > 0;
        } catch (Exception $e) {
            Log::warning('SambaAD loginEnUso falló', [
                'login' => $login,
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Crea un nuevo usuario en la OU delegada.
     *
     * Flujo: buscar por sAMAccountName en todo el dominio -> si existe, se
     * devuelven los datos de esa cuenta para que se provisione el
     * UserSubsystemAccount (no se modifica nada en el directorio).
     * Si não existe: add (cuenta deshabilitada) -> set unicodePwd -> habilitar (512).
     * Si algún paso posterior al add falla, se elimina la cuenta parcial.
     */
    public function createUser(array $userData, Subsystem $subsystem): SubsystemOperationResult
    {
        $samAccountName = trim((string) ($userData['usuario'] ?? ''));
        $nombreCompleto = trim((string) ($userData['nombre_completo'] ?? ''));

        if ($samAccountName === '' || $nombreCompleto === '') {
            return SubsystemOperationResult::fail('Faltam dados obrigatórios: usuario e nombre_completo');
        }

        if (strlen($samAccountName) > 20) {
            return SubsystemOperationResult::fail(
                "sAMAccountName '{$samAccountName}' excede o máximo de 20 caracteres do Active Directory"
            );
        }

        $emailCorporativo = $this->emailCorporativo($userData);

        if ($emailCorporativo === null) {
            return SubsystemOperationResult::fail(self::EMAIL_CORPORATIVO_NAO_DEFINIDO);
        }

        $baseDn = $this->getBaseDn($subsystem);
        $usersOu = $this->getUsersOu($subsystem);
        // El RDN (CN) debe coincidir con el atributo cn.
        $userDn = 'CN='.ldap_escape($nombreCompleto, '', LDAP_ESCAPE_DN).','.$usersOu;
        $ldap = null;

        try {
            $ldap = $this->connectAndBind($subsystem);

            // Idempotencia: el sAMAccountName es único en todo el dominio, así que
            // se busca desde la raíz (la cuenta puede estar en otra OU, p. ej. Users).
            $existente = $this->buscarPorSam($ldap, $baseDn, $samAccountName);
            if ($existente !== null) {
                return $this->resultadoCuentaExistente($existente);
            }

            $password = $userData['password_general'] ?? app(TemporaryPasswordGenerator::class)->generar();
            $domain = $this->getDomain($subsystem);
            $upn = "{$samAccountName}@{$domain}";

            $entry = [
                'objectClass' => ['top', 'person', 'organizationalPerson', 'user'],
                'sAMAccountName' => $samAccountName,
                'userPrincipalName' => $upn,
                'cn' => $nombreCompleto,
                'displayName' => $nombreCompleto,
                // Se crea deshabilitada; se habilita al final tras fijar la contraseña.
                'userAccountControl' => (string) self::UAC_DISABLED_ACCOUNT,
            ];

            $entry['mail'] = $emailCorporativo;

            if (! empty($userData['cpf'])) {
                $entry['employeeNumber'] = $this->limpiarDocumento($userData['cpf']);
            }

            // 1) Crear la cuenta
            if (! @ldap_add($ldap, $userDn, $entry)) {
                $error = $this->ldapError($ldap);

                // Carrera o rechazo por "já existe": se vuelve a buscar desde la raíz.
                // Solo se reutiliza si la cuenta existe de verdad por sAMAccountName.
                $existente = $this->buscarPorSam($ldap, $baseDn, $samAccountName);
                if ($existente !== null) {
                    return $this->resultadoCuentaExistente($existente);
                }

                return SubsystemOperationResult::fail(
                    "Erro ao criar usuário no Samba AD: {$error} (DN: {$userDn})"
                );
            }

            // 2) Fijar contraseña (requiere LDAPS y cumplir la política de complejidad)
            if (! @ldap_mod_replace($ldap, $userDn, ['unicodePwd' => $this->encodePassword($password)])) {
                $error = $this->ldapError($ldap);
                @ldap_delete($ldap, $userDn); // rollback

                return SubsystemOperationResult::fail(
                    "Usuário criado, mas não foi possível definir a senha (a criação foi revertida): {$error}"
                );
            }

            // 3) Habilitar la cuenta
            if (! @ldap_mod_replace($ldap, $userDn, ['userAccountControl' => (string) self::UAC_NORMAL_ACCOUNT])) {
                $error = $this->ldapError($ldap);
                @ldap_delete($ldap, $userDn); // rollback

                return SubsystemOperationResult::fail(
                    "Não foi possível habilitar a conta (a criação foi revertida): {$error}"
                );
            }

            return SubsystemOperationResult::ok(
                credencialUsuario: $samAccountName,
                externalAccountId: $samAccountName,
                estado: 'activo',
                raw: ['dn' => $userDn, 'sAMAccountName' => $samAccountName, 'upn' => $upn]
            );
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Resetea la contraseña utilizando la delegación Reset Password.
     */
    public function resetPassword(UserSubsystemAccount $account, string $newPassword): SubsystemOperationResult
    {
        $ldap = null;

        try {
            $subsystem = $account->subsystem;
            $ldap = $this->connectAndBind($subsystem);
            $userDn = $this->resolveUserDn($ldap, $account, $subsystem);

            if (! @ldap_mod_replace($ldap, $userDn, ['unicodePwd' => $this->encodePassword($newPassword)])) {
                return SubsystemOperationResult::fail(
                    'Não foi possível redefinir a senha no Samba AD: '.$this->ldapError($ldap)
                );
            }

            return SubsystemOperationResult::ok(mensaje: 'Senha redefinida com sucesso');
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Habilita/Deshabilita usuarios via userAccountControl bitwise.
     */
    public function suspendUser(UserSubsystemAccount $account, array $suspensionData): SubsystemOperationResult
    {
        return $this->toggleUserAccountControl($account, disable: true);
    }

    public function reactivateUser(UserSubsystemAccount $account, array $reactivationData = []): SubsystemOperationResult
    {
        return $this->toggleUserAccountControl($account, disable: false);
    }

    public function disableUser(UserSubsystemAccount $account, array $suspensionData = []): SubsystemOperationResult
    {
        return $this->suspendUser($account, []);
    }

    public function getUserStatus(UserSubsystemAccount $account): SubsystemOperationResult
    {
        $ldap = null;

        try {
            $subsystem = $account->subsystem;
            $ldap = $this->connectAndBind($subsystem);
            $userDn = $this->resolveUserDn($ldap, $account, $subsystem);

            $search = @ldap_read($ldap, $userDn, '(objectClass=*)', ['userAccountControl']);
            if (! $search) {
                return SubsystemOperationResult::fail('Usuário não encontrado em Samba AD');
            }

            $entries = @ldap_get_entries($ldap, $search);

            $uac = (int) ($entries[0]['useraccountcontrol'][0] ?? self::UAC_NORMAL_ACCOUNT);
            $isDisabled = ($uac & self::UAC_ACCOUNTDISABLE) === self::UAC_ACCOUNTDISABLE;

            return SubsystemOperationResult::ok(
                estado: $isDisabled ? 'suspendido' : 'activo',
                raw: ['userAccountControl' => $uac]
            );
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    public function supportsDeleteUser(): bool
    {
        return true;
    }

    public function deleteUser(UserSubsystemAccount $account): SubsystemOperationResult
    {
        $ldap = null;

        try {
            $subsystem = $account->subsystem;
            $ldap = $this->connectAndBind($subsystem);
            $userDn = $this->resolveUserDn($ldap, $account, $subsystem);

            if (! @ldap_delete($ldap, $userDn)) {
                return SubsystemOperationResult::fail(
                    'Não foi possível excluir o usuário no Samba AD: '.$this->ldapError($ldap)
                );
            }

            return SubsystemOperationResult::ok(estado: 'eliminado');
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    public function supportsUpdateUser(): bool
    {
        return true;
    }

    /**
     * Actualiza los atributos de contacto con ldap_mod_replace.
     *
     * Solo el nombre y el mail: sAMAccountName y userPrincipalName son la
     * identidad de la cuenta y no se tocan.
     *
     * El nombre va en displayName, y además en cn/givenName/sn. Ojo con `cn`:
     * forma parte del RDN del DN, así que cambiarlo exige **renombrar el objeto**
     * con ldap_rename, porque ldap_mod_replace lo rechaza. Por eso se resuelve
     * el DN real con resolveUserDn() y no se reconstruye a mano aquí.
     *
     * Si el rename falla se informa con un mensaje, sin dar la operación por
     * perdida: displayName y mail ya están aplicados y el usuario sigue siendo
     * reconocible en el directorio aunque conserve el CN viejo.
     */
    public function updateUser(UserSubsystemAccount $account, array $userData): SubsystemOperationResult
    {
        $ldap = null;

        try {
            $subsystem = $account->subsystem;
            $ldap = $this->connectAndBind($subsystem);
            $userDn = $this->resolveUserDn($ldap, $account, $subsystem);

            $nombre = trim((string) ($userData['nombre_completo'] ?? ''));

            if ($nombre === '') {
                return SubsystemOperationResult::fail('Falta nombre_completo para atualizar o usuário no Samba AD');
            }

            $partes = preg_split('/\s+/u', $nombre, 2);

            $entry = [
                'displayName' => $nombre,
                'givenName' => $partes[0],
                'sn' => $partes[1] ?? $partes[0],
            ];

            if ($this->emailCorporativo($userData) !== null) {
                $entry['mail'] = $this->emailCorporativo($userData);
            }

            if (! @ldap_mod_replace($ldap, $userDn, $entry)) {
                return SubsystemOperationResult::fail(
                    'Não foi possível atualizar os dados no Samba AD: '.$this->ldapError($ldap),
                );
            }

            // El CN solo cambia si el nombre cambió; si es el mismo, no hay nada
            // que renombrar y se evita una operación innecesaria en el directorio.
            $colaDn = substr($userDn, strpos($userDn, ',') + 1);
            $nuevoDn = 'CN='.ldap_escape($nombre, '', LDAP_ESCAPE_DN).','.$colaDn;

            if ($nuevoDn === $userDn) {
                return SubsystemOperationResult::ok(estado: 'activo', raw: ['dn' => $userDn]);
            }

            if (! @ldap_rename($ldap, $userDn, $nuevoDn, null, true)) {
                return SubsystemOperationResult::ok(
                    estado: 'activo',
                    mensaje: 'Dados atualizados, mas o nome completo não pôde ser aplicado ao CN: '.$this->ldapError($ldap),
                    raw: ['dn' => $userDn],
                );
            }

            if (! @ldap_mod_replace($ldap, $nuevoDn, ['cn' => $nombre])) {
                return SubsystemOperationResult::fail(
                    'Não foi possível atualizar o CN no Samba AD: '.$this->ldapError($ldap),
                );
            }

            return SubsystemOperationResult::ok(estado: 'activo', raw: ['dn' => $nuevoDn]);
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    // -----------------------------------------------------------------
    // Métodos Internos LDAP
    // -----------------------------------------------------------------

    /**
     * @return Connection
     */
    protected function connectAndBind(Subsystem $subsystem)
    {
        if (! extension_loaded('ldap')) {
            throw new RuntimeException('A extensão PHP ldap não está carregada neste processo (verifique CLI vs php-fpm).');
        }

        $config = $subsystem->api_config ?? [];

        // trim() elimina espacios, \r y \n que rompen la URI (típico de .env con CRLF).
        $host = trim((string) ($config['host'] ?? config('services.samba_ad.host', 'dc1.klios.br')));
        $port = (int) ($config['port'] ?? config('services.samba_ad.port', 636));
        $useLdaps = filter_var(
            $config['use_ldaps'] ?? config('services.samba_ad.use_ldaps', true),
            FILTER_VALIDATE_BOOLEAN
        );
        $tlsVerify = filter_var(
            $config['tls_verify'] ?? config('services.samba_ad.tls_verify', true),
            FILTER_VALIDATE_BOOLEAN
        );
        $caCertPath = trim((string) ($config['ca_cert_path'] ?? ''));

        if ($host === '') {
            throw new RuntimeException('Host do Samba AD vazio em api_config (execute o SubsystemSeeder).');
        }

        $protocol = $useLdaps ? 'ldaps://' : 'ldap://';
        $ldapUri = "{$protocol}{$host}:{$port}";

        // Opciones TLS globales: deben fijarse ANTES de ldap_connect().
        if (! $tlsVerify) {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
        } else {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);

            if ($caCertPath !== '') {
                if (! is_readable($caCertPath)) {
                    throw new RuntimeException(
                        "El certificado CA '{$caCertPath}' não existe o no es legible por el usuario del proceso PHP."
                    );
                }
                ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $caCertPath);
            }
        }

        // Aplica las opciones TLS a un contexto nuevo (necesario en procesos long-running como Octane/queue).
        /*         if (defined('LDAP_OPT_X_TLS_NEWCTX')) {
                    @ldap_set_option(null, LDAP_OPT_X_TLS_NEWCTX, 0);
                } */

        $ldap = @ldap_connect($ldapUri);
        if (! $ldap) {
            throw new RuntimeException(
                "Não foi possível conectar al DC Active Directory: {$host} (URI: '{$ldapUri}', longitud: ".strlen($ldapUri).')'
            );
        }

        ldap_set_option($ldap, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($ldap, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($ldap, LDAP_OPT_NETWORK_TIMEOUT, 10);

        $bindDn = trim((string) ($config['bind_dn'] ?? config('services.samba_ad.bind_dn')));
        $bindPassword = (string) ($config['bind_password'] ?? config('services.samba_ad.bind_password'));

        if (! @ldap_bind($ldap, $bindDn, $bindPassword)) {
            $error = $this->ldapError($ldap);
            $this->unbind($ldap);

            throw new RuntimeException("Falha de autenticação Bind ({$bindDn}) contra {$ldapUri}: {$error}");
        }

        return $ldap;
    }

    /**
     * Busca una cuenta de usuario por sAMAccountName desde $baseDn (raíz del
     * dominio) y devuelve sus datos normalizados, o null si não existe.
     *
     * El sAMAccountName es único en todo el dominio, por eso la búsqueda no se
     * limita a una OU. El DN devuelto es el real, estén donde estén (Usuarios, Users...).
     *
     * @return array{dn: string, sam: string, cn: ?string, nombre_completo: ?string, email_personal: ?string, cpf: ?string, upn: ?string, uac: int, estado: string}|null
     */
    private function buscarPorSam($ldap, string $baseDn, string $sam): ?array
    {
        $filter = '(&(objectCategory=person)(objectClass=user)(sAMAccountName='.$this->escapeFilter($sam).'))';

        $search = @ldap_search(
            $ldap,
            $baseDn,
            $filter,
            ['cn', 'displayName', 'sAMAccountName', 'userPrincipalName', 'mail', 'employeeNumber', 'userAccountControl'],
            0,
            1
        );

        if (! $search) {
            return null;
        }

        $entries = @ldap_get_entries($ldap, $search);

        if (! $entries || ($entries['count'] ?? 0) === 0) {
            return null;
        }

        $e = $entries[0];
        $uac = (int) ($e['useraccountcontrol'][0] ?? self::UAC_NORMAL_ACCOUNT);
        $deshabilitada = ($uac & self::UAC_ACCOUNTDISABLE) === self::UAC_ACCOUNTDISABLE;

        return [
            'dn' => $e['dn'],
            // Se lee del directorio y no del input, por si normaliza mayúsculas.
            'sam' => $e['samaccountname'][0] ?? $sam,
            'cn' => $e['cn'][0] ?? null,
            'nombre_completo' => $e['displayname'][0] ?? $e['cn'][0] ?? null,
            'email_personal' => $e['mail'][0] ?? null,
            'cpf' => $e['employeenumber'][0] ?? null,
            'upn' => $e['userprincipalname'][0] ?? null,
            'uac' => $uac,
            'estado' => $deshabilitada ? 'suspendido' : 'activo',
        ];
    }

    /**
     * Resultado para una cuenta que ya existía: lleva los datos reales de la
     * cuenta (id externo, login, estado y atributos) para que quien llama
     * provisione el UserSubsystemAccount con ellos. No modifica el directorio.
     *
     * @param  array{dn: string, sam: string, cn: ?string, nombre_completo: ?string, email_personal: ?string, cpf: ?string, upn: ?string, uac: int, estado: string}  $existente
     */
    private function resultadoCuentaExistente(array $existente): SubsystemOperationResult
    {
        return SubsystemOperationResult::ok(
            credencialUsuario: $existente['sam'],
            externalAccountId: $existente['sam'],
            estado: $existente['estado'],
            mensaje: 'O usuário já existia no Samba AD, foi reutilizado',
            raw: [
                'existente' => true,
                'dn' => $existente['dn'],
                'sAMAccountName' => $existente['sam'],
                'upn' => $existente['upn'],
                'cn' => $existente['cn'],
                'nombre_completo' => $existente['nombre_completo'],
                'email_personal' => $existente['email_personal'],
                'cpf' => $existente['cpf'],
                'userAccountControl' => $existente['uac'],
            ],
        );
    }

    private function toggleUserAccountControl(UserSubsystemAccount $account, bool $disable): SubsystemOperationResult
    {
        $ldap = null;

        try {
            $subsystem = $account->subsystem;
            $ldap = $this->connectAndBind($subsystem);
            $userDn = $this->resolveUserDn($ldap, $account, $subsystem);

            $search = @ldap_read($ldap, $userDn, '(objectClass=*)', ['userAccountControl']);
            if (! $search) {
                return SubsystemOperationResult::fail('Usuário não encontrado');
            }

            $entries = @ldap_get_entries($ldap, $search);
            $currentUac = (int) ($entries[0]['useraccountcontrol'][0] ?? self::UAC_NORMAL_ACCOUNT);

            $newUac = $disable
                ? ($currentUac | self::UAC_ACCOUNTDISABLE)
                : ($currentUac & ~self::UAC_ACCOUNTDISABLE);

            if (! @ldap_mod_replace($ldap, $userDn, ['userAccountControl' => (string) $newUac])) {
                return SubsystemOperationResult::fail(
                    'Erro ao atualizar userAccountControl: '.$this->ldapError($ldap)
                );
            }

            return SubsystemOperationResult::ok(estado: $disable ? 'suspendido' : 'activo');
        } catch (Exception $e) {
            return SubsystemOperationResult::fail($e->getMessage());
        } finally {
            $this->unbind($ldap);
        }
    }

    /**
     * Resuelve el DN real buscando por sAMAccountName desde la raíz del dominio
     * (el CN ya no es el sAMAccountName y la cuenta puede estar en cualquier OU).
     */
    private function resolveUserDn($ldap, UserSubsystemAccount $account, Subsystem $subsystem): string
    {
        $samAccountName = (string) $account->external_account_id;
        $baseDn = $this->getBaseDn($subsystem);

        $existente = $this->buscarPorSam($ldap, $baseDn, $samAccountName);

        if ($existente !== null) {
            return $existente['dn'];
        }

        throw new RuntimeException("Usuário '{$samAccountName}' não encontrado em {$baseDn}");
    }

    private function ldapError($ldap): string
    {
        $errno = ldap_errno($ldap);
        $error = ldap_error($ldap);
        $diagnostic = '';
        @ldap_get_option($ldap, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diagnostic);

        $message = "[{$errno}] {$error}";
        if (! empty($diagnostic)) {
            $message .= " - {$diagnostic}";
        }

        return $message;
    }

    protected function unbind($ldap): void
    {
        if ($ldap) {
            @ldap_unbind($ldap);
        }
    }

    protected function escapeFilter(string $value): string
    {
        return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
    }

    private function encodePassword(string $password): string
    {
        return iconv('UTF-8', 'UTF-16LE', '"'.$password.'"');
    }

    /**
     * Raíz del dominio, desde donde se buscan las cuentas existentes.
     */
    protected function getBaseDn(Subsystem $subsystem): string
    {
        return trim((string) ($subsystem->api_config['base_dn'] ?? config('services.samba_ad.base_dn', 'DC=klios,DC=br')));
    }

    /**
     * OU donde se CREAN los usuarios nuevos.
     */
    private function getUsersOu(Subsystem $subsystem): string
    {
        return trim((string) ($subsystem->api_config['users_ou'] ?? config('services.samba_ad.users_ou', 'OU=Usuarios,DC=klios,DC=br')));
    }

    private function getDomain(Subsystem $subsystem): string
    {
        return trim((string) ($subsystem->api_config['dominio'] ?? config('services.samba_ad.dominio', 'klios.br')));
    }

    private function limpiarDocumento(string $documento): string
    {
        return preg_replace('/\D/', '', $documento) ?? '';
    }

    private function resolveSubsystem(): Subsystem
    {
        return Subsystem::where('slug', 'sambaad')->firstOrFail();
    }
}
