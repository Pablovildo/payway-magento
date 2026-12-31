# Guia completo do módulo

[Español](guia.es.md) · [English](guide.en.md) · **Português**

Versão documentada: 0.1.3. Última atualização: 31 de dezembro de 2026.

## 1. Resumo

Este módulo recebe pagamentos com cartão em lojas **Adobe Commerce 2.4.9** da Argentina por meio da [Payway](https://documentacion-ventasonline.payway.com.ar) (antiga Decidir). Funciona com PHP 8.5 e foi pensado para trabalhar com o [Antifraude ClearSale para Adobe Commerce](https://github.com/Pablovildo/clearsale-magento): entrega todos os dados do cartão de que a análise de fraude precisa.

**Estado:** pronto para que uma equipe técnica valide em uma loja de testes. **Ainda não deve ser usado em produção**, porque faltam os testes da [seção 10](#10-o-que-foi-testado-e-o-que-falta).

É um projeto independente, escrito do zero. Não é um produto oficial da Payway, da ClearSale nem da Adobe.

Os textos do painel e do checkout estão em espanhol. Este guia os cita com a tradução.

## 2. Como funciona

1. **O cliente preenche o cartão.** O número e o código de segurança vão direto do navegador para a Payway, que devolve um token de uso único.
2. **A loja cobra.** O servidor envia à Payway o token, o valor e as parcelas, com a chave privada.
3. **A Payway responde.** Se aprova, o Magento cria o pedido. Se recusa, nenhum pedido é criado e o cliente vê o motivo.
4. **A ClearSale recebe o pedido** com os dados completos do cartão. Antes disso, a Payway confirma esses dados.

### Cobrar na compra ou depois

| Ajuste "Cuándo cobrar" (quando cobrar) | Na compra | Com a ClearSale |
|---|---|---|
| "Al comprar" (na compra) | O cartão é cobrado e a fatura é criada | A análise acontece depois da cobrança. Se for recusado, a loja decide se devolve |
| "Después: autorizar y cobrar al facturar" (depois: autorizar e cobrar ao faturar) | O valor é reservado sem cobrança | A análise acontece **antes** da cobrança. Se for aprovado, é cobrado; se for recusado, a autorização é anulada |

**Recomendação:** peça à Payway que configure a loja em **duas etapas** e escolha a segunda opção. Isso evita cobrar e devolver compras fraudulentas. A Payway dá 15 dias corridos para cobrar. Visa Débito não aceita essa modalidade.

O ajuste e a configuração da Payway deveriam coincidir. Se não coincidirem, o módulo se adapta:

- **A loja cobra na compra e a Payway trabalha em duas etapas:** o módulo cobra a autorização na hora.
- **A loja autoriza e a Payway trabalha em uma etapa:** a Payway cobra do mesmo jeito. O pedido avisa, e criar a fatura não cobra de novo.

### Proteção contra cobranças duplicadas

- Cada tentativa leva uma referência única. Se a resposta da Payway se perde, o módulo procura o pagamento por essa referência em vez de cobrar outra vez.
- Se não se sabe o que aconteceu, o pedido fica em "Payment Review" e é consultado a cada cinco minutos durante uma hora, e depois uma vez por hora durante três dias. Depois, um comentário avisa que é preciso verificá-lo à mão. Se após 20 minutos a Payway não conhece o pagamento, o pedido é cancelado.
- Se a Payway cobrou mas o Magento não conseguiu salvar o pedido, a cobrança é devolvida automaticamente. Se não for possível na hora, a tarefa agendada faz isso.
- Enquanto uma tentativa anterior do mesmo carrinho estiver em dúvida, não se cobra outra.
- Antes de devolver, o módulo compara o saldo com a Payway. Se uma devolução anterior já foi feita mas o Magento não a salvou, apenas a registra. Se os valores não coincidem, não devolve nada e avisa.

## 3. Requisitos

- Adobe Commerce 2.4.9 com PHP 8.5. Também aceita PHP 8.4 e Magento Open Source 2.4.9.
- Loja com moeda base e moeda de compra em pesos argentinos (ARS), e HTTPS em produção.
- Chave pública e chave privada da Payway para cada ambiente. São fornecidas por soporte@payway.com.ar.
- O cron do Magento em funcionamento.
- O checkout do Magento com o tema Luma ou um derivado.
- Para a análise de fraude, o módulo da ClearSale 0.3.3 ou posterior. Atualize os dois módulos juntos.

## 4. Instalação

1. Descompacte o ZIP na raiz do Magento. Os arquivos ficam em `app/code/Csfm/Payway`.
2. Execute estes comandos:

```bash
bin/magento module:enable Csfm_Payway
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

3. Abra **Stores > Configuration > Sales > Payment Methods > Payway Argentina**.
4. Mantenha o ambiente de testes e informe suas chaves. Ao salvar, com o meio ativado, a conexão é verificada.
5. Preencha as parcelas dos cartões habilitados na sua conta.
6. Faça uma compra de teste.

Pode conviver com outro módulo da Payway: usa um código próprio, `csfm_payway`. Para não mostrar duas vezes o mesmo meio, ative apenas um.

No Adobe Commerce na nuvem, adicione o módulo ao repositório do projeto e habilite-o em `app/etc/config.php`.

Para gerar o ZIP a partir do repositório, execute `bin/build.sh`. O arquivo fica em `dist/`.

## 5. Ajustes

Todos podem ser definidos por site ou por visão de loja.

| Ajuste | Uso | Valor inicial |
|---|---|---|
| Activar (ativar) | Mostra o meio de pagamento na loja | Não |
| Título | Nome que o cliente vê | Tarjeta de crédito o débito |
| Ambiente | Testes ou produção. Um pagamento é sempre devolvido no ambiente em que foi cobrado | Testes |
| Claves (chaves) | Públicas e privadas de cada ambiente. As privadas são guardadas criptografadas | Vazio |
| Cuándo cobrar (quando cobrar) | Na compra, ou autorizar e cobrar depois | Na compra |
| Cobrar o anular según ClearSale (cobrar ou anular conforme a ClearSale) | Aplica a decisão às autorizações | Sim |
| Tarjetas y cuotas (cartões e parcelas) | Planos de cada cartão | Visa e Mastercard, 1 pagamento |
| Nombre en el resumen (nome na fatura) | Até 25 caracteres, para a fatura do cartão | Vazio |
| No usar Cybersource (não usar Cybersource) | Só se os pagamentos forem recusados com `cybersource_error` | Não |
| Orden (ordem) | Posição entre os meios de pagamento | Vazio |

As chaves privadas também podem ser definidas com `bin/magento config:sensitive:set`.

### Planos de parcelas

Cada plano é escrito como `parcelas=código:coeficiente`. O código e o coeficiente são opcionais.

| Texto | O que oferece |
|---|---|
| `1` | Um pagamento |
| `1, 3, 6` | 1, 3 e 6 parcelas sem acréscimo |
| `1, 6:1.15` | 1 pagamento, ou 6 parcelas com 15 % de acréscimo |
| `3=13` | 3 parcelas, informadas à Payway com o código de plano 13 |

- O acréscimo aparece como "Costo de financiación" (custo de financiamento) no resumo da compra, no pedido, na fatura, na nota de crédito e nos e-mails. É somado sem impostos: consulte seu contador para saber se eles se aplicam.
- A Payway e a ClearSale recebem o mesmo total que o pedido mostra.
- Cartões de débito e pré-pagos só aceitam 1 parcela.
- A loja é responsável por informar o custo financeiro total (CFT) exigido pelas normas argentinas. O módulo mostra a parcela e o total, não o CFT.

## 6. Uso com a ClearSale

1. Instale [o módulo da ClearSale](https://github.com/Pablovildo/clearsale-magento), versão 0.3.3 ou posterior. Ele reconhece este meio de pagamento sem configuração adicional.
2. Desative o modo passivo quando quiser que as decisões sejam aplicadas. No modo passivo, as autorizações são cobradas ou anuladas à mão.

| Decisão | Pagamento autorizado | Pagamento já cobrado |
|---|---|---|
| Aprovado | É cobrado e a fatura é criada | O pedido é liberado |
| Recusado | É anulado e o pedido é cancelado | O pedido fica retido. **Não é devolvido automaticamente** |

Se a cobrança ou a anulação automática falhar, o pedido fica com um comentário. Quando o resultado não pôde ser salvo, ela é repetida a cada cinco minutos, até 12 vezes; depois, um comentário pede para cobrar ou anular à mão.

Se alguém liberar o pedido com **Unhold** antes da decisão, o módulo respeita essa mudança e **não cobra nem anula a autorização**. Um comentário avisa que isso deve ser feito à mão antes de enviar o pedido.

### Dados que a ClearSale recebe

| Dado | Campo da ClearSale | Origem |
|---|---|---|
| Primeiros 6 dígitos (BIN) | `CardBin` | Payway |
| Últimos 4 dígitos | `CardEndNumber` | Payway |
| Titular | `CardHolderName` | Payway |
| Documento do titular (DNI) | `LegalDocument` | Payway |
| Vencimento | `CardExpirationDate` | Formulário |
| Bandeira | `CardType` | Cartão escolhido, validado pela Payway |
| Parcelas reais | `QtyInstallments` | Plano escolhido |
| Comprovante | `Nsu` | Payway |
| ID do pagamento | `TRANSACTION_ID` | Payway |
| Valor com acréscimo | `Amount`, `TotalOrder` | Pedido |

"Payway" significa que o dado é consultado na Payway depois do pagamento: não se confia no que o navegador enviou. Se essa consulta falhar, ou se o pagamento foi confirmado mais tarde, usa-se o do formulário.

## 7. Operação diária

| Tarefa | Como fazer |
|---|---|
| Cobrar uma autorização | Criar a fatura com "Capture Online" |
| Anular uma autorização | **Cancel** ou **Void** no pedido |
| Devolver tudo ou uma parte | Nota de crédito **a partir da fatura**, com o botão **Refund** |
| Verificar um pagamento sem confirmação | É automático; o pedido está em "Payment Review" |

- "Refund Offline" registra a devolução no Magento, mas **não devolve o dinheiro**.
- Quando a ClearSale aprova e a cobrança é feita, a fatura é criada e o Magento a envia por e-mail se esse aviso estiver ativado.
- Se o módulo cancelar um pedido, o cupom usado volta a ficar disponível.
- Uma autorização é cobrada por inteiro: se uma parte for faturada com cobrança, também pela API, o módulo recusa. O mesmo ocorre se a Payway já cobrou porque a loja opera em uma etapa: fature o pedido inteiro, ou o que falta faturar. Um pedido já cobrado e faturado em parte não pode ser cancelado.
- Se a Payway não confirmar uma devolução, verifique o pagamento no painel dela antes de repetir.
- Se a Payway recusar uma devolução ou uma anulação, o Magento não a registra e mostra o motivo.
- Se a Payway informar um valor diferente do pedido, fica um comentário para revisá-lo.
- O bloco do pagamento no pedido mostra estado, ID, comprovante, parcelas e a data limite para cobrar.

## 8. Segurança e privacidade

- O número completo e o código de segurança nunca chegam à loja.
- O token, o titular e o DNI são usados em memória durante a compra. Este módulo não os guarda.
- No pedido ficam BIN, últimos 4 dígitos, vencimento, bandeira, parcelas, comprovante e IDs.
- O módulo da ClearSale guarda titular e DNI criptografados até que a ClearSale o aceite.
- O registro `var/log/payway.log` não contém dados pessoais, de cartão nem chaves.
- O servidor recalcula o acréscimo e não aceita planos que não estejam nos ajustes.
- Antes de cobrar, apagam-se do carrinho os dados de pagamento que só este módulo pode escrever: ninguém pode apresentar uma compra como já paga.
- O formulário está na página da loja, então a loja continua tendo obrigações PCI DSS. Confirme com a Payway qual questionário se aplica.
- Mencione a Payway e a ClearSale na política de privacidade.

## 9. Problemas frequentes

| Sintoma | Causa provável |
|---|---|
| O meio de pagamento não aparece | Faltam chaves ou cartões, a moeda não é ARS ou a produção não tem HTTPS |
| "No pudimos conectar con Payway" (não conseguimos conectar com a Payway) no formulário | Chave pública incorreta, sem conexão ou uma política CSP própria que bloqueia a Payway |
| "El número no corresponde a la tarjeta elegida" (o número não corresponde ao cartão escolhido) | O cliente escolheu crédito com um cartão de débito, ou o contrário |
| Recusa com `cybersource_error` | A conta tem Cybersource ativo: use o ajuste ou peça à Payway que o desative |
| Pedidos parados em "Payment Review" | O cron do Magento não funciona ou a Payway não responde. Veja `var/log/payway.log` |
| "El total cambió" (o total mudou) | Outro módulo alterou o total depois do cálculo do acréscimo. Verifique a ordem dos totais |

O módulo já permite os dois endereços da Payway na política CSP do Magento.

## 10. O que foi testado e o que falta

Testes de 30 de dezembro de 2026 com PHP 8.5 e o código do Magento Open Source 2.4.9, a base do Adobe Commerce. O código próprio do Adobe Commerce exige uma licença e não pôde ser usado.

| Área | Estado |
|---|---|
| Compilação do Magento e arquivos XML | Correta |
| Cobrança, fatura, acréscimo, autorização, anulação, devolução, respostas perdidas e decisão da ClearSale | 100 verificações com as classes do Magento e uma Payway simulada, sem banco de dados |
| Os dois módulos juntos: retenção, decisão, cobrança, anulação e falhas intermediárias | 69 verificações simuladas, feitas durante uma auditoria. Não estão no repositório |
| Os dois módulos juntos, ao acaso | Cerca de 50.000 compras simuladas com interrupções, respostas perdidas e erros em pontos aleatórios. Sem cobranças perdidas nem duplicadas com a versão final. Não estão no repositório |
| Formulário no Chromium com os arquivos do checkout do Magento | Correto, com a loja e a Payway simuladas. O número e o código não chegam à loja |
| Cobrança no ambiente de testes real da Payway | **Não testado com este módulo.** Usa as mesmas operações que o [Payway para WooCommerce](https://github.com/Pablovildo/payway-woocommerce), que foi testado lá |
| Loja Adobe Commerce instalada: banco de dados, checkout completo, painel e cron | **Não testado** |
| Produção | **Não testado** |

### Lista de validação

- [ ] Instalação em uma loja de testes com Adobe Commerce 2.4.9 e PHP 8.5.
- [ ] Compra manual com um navegador de computador e um de celular, como visitante e com conta.
- [ ] Compra com as chaves de teste da loja: pedido, fatura e totais corretos.
- [ ] Compra parcelada com acréscimo: o mesmo total no resumo, no pedido, na fatura, nos e-mails e na Payway.
- [ ] Autorização, cobrança a partir da fatura e anulação.
- [ ] Devolução parcial e total a partir da fatura.
- [ ] Recusa real de um cartão.
- [ ] Decisão da ClearSale: aprovada cobra, recusada anula.
- [ ] Cupons, cartões-presente, pontos e crédito da loja junto com parcelas.
- [ ] Cada cartão e plano que será oferecido, incluindo os códigos de plano.
- [ ] Primeira compra em produção de baixo valor, com sua devolução.
- [ ] Revisão de código e de segurança por outra pessoa.

## 11. Limitações

- **3D Secure:** não está incluído. Para desenvolvê-lo são necessárias chaves de uma loja com 3DS habilitado.
- **Cybersource:** seus dados não são enviados. A análise é feita pela ClearSale.
- **Checkout:** não funciona com Hyvä Checkout, GraphQL nem aplicativos próprios, porque precisam do seu próprio formulário.
- **Pedidos criados no painel e envio a vários endereços:** o meio de pagamento não é oferecido.
- **Pedidos assíncronos (`AsyncOrder`):** não devem ser ativados. O pagamento seria processado fora da compra, sem o token.
- **Não inclui:** cartões salvos, assinaturas, pagamentos em dinheiro, link de pagamento nem pagamentos divididos.
- **Sem avisos da Payway:** sua documentação não oferece um webhook. Uma devolução feita no painel da Payway não aparece no Magento.
- **Idioma:** os textos estão em espanhol. Podem ser traduzidos com um pacote de idioma do Magento.

## 12. Contrato para outros módulos

Os dados são lidos com `$order->getPayment()->getAdditionalInformation()`.

| Chave | Conteúdo |
|---|---|
| `state` | `captured`, `authorized`, `voided`, `rejected` ou `pending` |
| `payment_id`, `reference`, `mode` | ID da Payway, referência da loja e ambiente |
| `cents`, `refunded_cents` | Valor cobrado e devolvido, em centavos |
| `payment_method_id`, `card_name` | Cartão |
| `bin`, `last_four_digits`, `cc_exp_month`, `cc_exp_year` | Dados permitidos do cartão |
| `installments` | Quantidade real de parcelas |
| `ticket`, `authorization`, `authorized_at` | Comprovante, código de autorização e data |

O acréscimo está em `csfm_payway_fee` e `base_csfm_payway_fee` do pedido, da fatura e da nota de crédito.

| Evento | Uso |
|---|---|
| `csfm_payway_card_verified` | Emitido por este módulo com `quote_id` e `card`: titular e DNI confirmados pela Payway |
| `csfm_clearsale_decision` | Este módulo o escuta. Recebe `order` e `is_approved` |
| `csfm_payway_confirmed` | Emitido por este módulo com `order` quando um pagamento pendente é confirmado |

Para completar o pagamento antes do envio, use um plugin do Magento sobre `Csfm\Payway\Model\Api::pay`.

## 13. Estrutura do código

| Arquivo em `src/` | Responsabilidade |
|---|---|
| `Model/Payments.php` | Cobrar, confirmar, capturar, anular e devolver |
| `Model/Attempts.php` | Cobranças em andamento e devolução das que ficam sem pedido |
| `Model/Orders.php` | Pagamentos pendentes e decisão da ClearSale |
| `Model/Api.php` | Cliente da API da Payway |
| `Model/Cards.php` | Cartões e planos |
| `Model/Fee.php`, `Model/Total/` | Acréscimo |
| `Model/Messages.php` | Mensagens de recusa |
| `Gateway/Command.php`, `etc/di.xml` | União com o sistema de pagamentos do Magento |
| `Observer/`, `Cron/Run.php` | Eventos e tarefa agendada |
| `Block/`, `Plugin/ShowFee.php` | Painel, detalhe do pagamento e totais |
| `view/frontend/web/js/card-form.js` | Formulário e token |
| `view/frontend/web/js/view/payment/method-renderer.js` | União com o checkout |

Os testes não precisam de uma loja instalada:

```bash
MAGENTO_PATH=/caminho/do/magento php tests/run.php
```

Use uma cópia sem compilar, ou seja, sem `generated/metadata`.
