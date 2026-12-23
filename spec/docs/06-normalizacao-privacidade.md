# 06. Normalização e dados pessoais

Poder consultar a API não autoriza, por si, a conservar dados pessoais. O filtro corre antes da primeira escrita, incluindo arquivo bruto, registos de erro e quarentena.

## Filtro (lista de permissões)
Só passam os campos mapeados em 03. Removidos: `executados` (fica a contagem), nome e contactos do gestor, campos de sessão.

## Máscara de texto
Aplicar a título, descrição, observações, legendas, ónus, anexos e visitas.

| Alvo | Regra | Substituição |
| --- | --- | --- |
| Email | `[\w.+-]+@[\w-]+\.[\w.]+` | `[email]` |
| Telefone | `(\+351\s?)?\b[29]\d{2}\s?\d{3}\s?\d{3}\b` | `[telefone]` |
| NIF | 9 dígitos com dígito de controlo válido, ou após "NIF" | `[nif]` |
| Nomes | nomes presentes em `executados` e no gestor desse evento, sem diferenciar acentos | `[nome]` |

A lista de nomes existe só em memória. Nomes de terceiros podem escapar: rever uma amostra semanal. Um valor monetário não deve ser confundido com telefone (testar).

## Identificador do processo
`HMAC-SHA256(PROCESS_HMAC_KEY, maiúsculas(sem espaços(processoNumero)))`. É pseudonimização. A chave fica fora da base de dados; mudá-la obriga a manter a anterior para ligar eventos.

## Outras regras
- Interface pública: morada sem número nem fração.
- Fotografias podem mostrar pessoas ou matrículas: permitir ocultar e remover.
- Manter registo de tratamento, avaliação de impacto e contacto para exercício de direitos.
- As [regras da plataforma](https://files.diariodarepublica.pt/2s/2015/11/219000000/3226332267.pdf) preveem destruição de dados pessoais 10 anos após o leilão.

## Atributos derivados do texto
| Chave | Valores | Exemplos de indício |
| --- | --- | --- |
| quota_parte | fração | "1/5 -", "(4986/100000)" |
| lote | sim | "lote composto por" |
| ocupacao | desocupado, arrendado, ocupado | "desocupado", "arrendamento" |
| aceita_abaixo | nao | "só serão aceites propostas de valor igual ou superior" |
| estado_fisico | ruina, obras, bom | "em ruínas", "bom estado" |

Cada atributo guarda excerto (já mascarado), versão do extrator e confiança. Uma negação ("não está desocupado") tem de ser testada.

## Geografia
Resolver DICOFRE pelos códigos do registo predial; em falta, por nomes contra a CAOP; em falta, por ponto em polígono. Registar divergências, sobretudo em uniões ou desagregações de freguesias.
