# 03. Dicionário de dados (fonte → base de dados)

L = listagem · A = detalhe ativo · T = detalhe terminado

| Campo | L | A | T | Destino | Transformação |
| --- | :-: | :-: | :-: | --- | --- |
| referencia | x | x | x | evento.referencia | `^(LO\|NP)\d+$`; chave natural |
| id | x | x | x | evento.id_origem | inteiro |
| origem | x | x | x | evento.origem_id | significado desconhecido |
| verbaId | | x | | evento.verba_id | guardar; não usar em ligações |
| modalidadeId | x | x | x | evento.modalidade | 1 LO, 2 NP |
| tipoId / tipo | id | x | | evento.tipo_id, codigo | |
| subtipoId / subtipo | id | x | | evento.subtipo_id, codigo | texto aprendido no detalhe |
| tipologiaId / tipologia | id | x | | evento.tipologia_id, codigo | idem |
| titulo | x | x | | evento.titulo | aparar e mascarar |
| descricao, observacoes | | x | | evento.* | mascarar (06) |
| dataInicio | x | x | x | evento.data_inicio | Europe/Lisbon → timestamptz |
| dataFimInicial | | x | x | evento.data_fim_inicial | idem |
| dataFim | x | x | x | evento.data_fim | idem |
| valorBase, valorMinimo | x | x | x | evento.* | numeric(14,2) |
| valorAbertura | | x | x | evento.valor_abertura | numeric(14,2) |
| lanceAtual | x | x | x | evento.lance_atual, lance | 0 → NULL (inferido: sem lance) |
| lanceAtualId | | | x | lance.lance_id_origem | opcional |
| ivaCobrar, ivaPercentagem | | x | | evento.iva_* | taxa só é relevante se cobrar |
| iniciado, terminado, cancelado | x | x | x | evento.* | booleano |
| ultimos5m | x | x | x | observação | |
| informacaoMinima | | x | x | (controlo) | decide o tipo de gravação |
| moradaDistrito/Concelho/Freguesia | x | x | | evento.* | manter texto; resolver DICOFRE |
| morada, moradaNumero, moradaAndar, moradaCP | | x | | evento.rua… | vazio → NULL |
| coordenadasLAT/LON | | x | | evento.geom | texto → Point 4326; fora de Portugal → NULL + alerta |
| areaUtilPrivativa, areaUtilDependente, areaTotal | | x | | evento.area_* | m²; 0 mantém-se, mas é excluído de €/m² |
| descPredial[] | | x | | registo_predial | 1:N |
| descPredial[].artigos[] | | x | | artigo_matricial | 1:N |
| distritoDesc + concelhoDesc + freguesiaDesc | | x | | dicofre | prefixos "12","14","04" → 121404; validar na CAOP |
| processoNumero, processoId | | x | | evento.processo_hmac | HMAC-SHA256 do número; id descartado |
| processoTribunal, processoComarca(Codigo) | | x | | tribunal | |
| gestorId, gestorTipoId, gestorTipo, gestorCedula | | x | x | gestor | tipos vistos: 1 Agente de Execução, 2 Administrador Judicial |
| cerimoniaId, cerimoniaLocal, cerimoniaMorada | | x | ? | evento.extra.cerimonia | |
| capa, fotos[] | capa | x | | media | |
| onus[], anexos[], visitas[] | | x | | evento.extra | estrutura a testar; mascarar |
| matricula, osae360 | | x | | evento.extra | |
| executados | | x | | evento.num_executados | contar e descartar |
| gestorNome/Email/Telefone/Fax/Morada/Horario | | x | x | nenhum | descartar |
| favorito, licitado, primeiraProposta, info* | x | x | x | nenhum | descartar |
| dataServidor, dataAtualizacao | | x | x | versao.data_servidor | fora do hash |

**Campo desconhecido:** guardar em `evento.extra` depois de mascarar e criar alerta. Se o nome sugerir pessoa (nome, nif, email, telefone, morada), descartar o valor até revisão.

## Códigos
subtipoId 2 = Moradia e tipologiaId 7 = T5 (observado). Os restantes são aprendidos a partir do detalhe.
