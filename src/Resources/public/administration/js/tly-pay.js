(()=>{var{ApiService:_}=Shopware.Classes,d=class extends _{constructor(t,a){super(t,a,"_action/tly-pay","application/json"),this.name="tlyPayApiService"}request(t,a,n=null,i={}){let s=`${this.getApiBasePath()}/${a}`,y=this.getBasicHeaders();return(t==="get"?this.httpClient.get(s,{params:i,headers:y}):this.httpClient.post(s,n,{headers:y})).then(Q=>_.handleResponse(Q))}status(t){return this.request("get","connection",null,{sales_channel_id:t})}overview(){return this.request("get","connections")}start(t,a,n){return this.request("post","connect/start",{sales_channel_id:t,domain_id:a,popup:n?"1":"0"})}complete(t,a,n){return this.request("post","connect/complete",{sales_channel_id:t,state:a,code:n})}retry(t,a){return this.request("post","connect/retry",{sales_channel_id:t,state:a})}disconnect(t,a){return this.request("post","connection/disconnect",{sales_channel_id:t,confirm:a?"1":"0"})}saveCheckout(t,a,n,i){return this.request("post","settings",{sales_channel_id:t,checkout_mode:a,checkout_icons:n,checkout_coin_names:i})}syncIcons(t){return this.request("post","checkout-icons/sync",{sales_channel_id:t})}saveSite(t){return this.request("post","site",{site_mode:t})}orders(t,a,n){return this.request("get","orders",null,{sales_channel_id:t,status:a,page:n})}order(t){return this.request("get",`orders/${t}`)}reconcile(t){return this.request("post",`orders/${t}/reconcile`,{})}};Shopware.Service().register("tlyPayApiService",()=>new d(Shopware.Application.getContainer("init").httpClient,Shopware.Service("loginService")));var f=`{% block tly_pay_index %}
<sw-page class="tly-pay-index">
    <template #smart-bar-header>
        <h2>{{ $t('tly-pay.general.title') }}</h2>
    </template>

    <template #content>
        <sw-card-view>
            {% block tly_pay_index_hero %}
            <header class="tly-pay-hero">
                <div class="tly-pay-hero__brand">
                    <span class="tly-pay-hero__mark"><img :src="markSrc" alt="" width="48" height="23"></span>
                    <div>
                        <h1 class="tly-pay-hero__title">{{ $t('tly-pay.general.heroTitle') }}</h1>
                        <p class="tly-pay-hero__subtitle">{{ $t('tly-pay.general.heroSubtitle') }}</p>
                    </div>
                </div>
                <div class="tly-pay-hero__status">
                    <span :class="['tly-pay-status', \`tly-pay-status--\${state}\`]">
                        <span class="tly-pay-status__dot" aria-hidden="true"></span>
                        {{ $t(\`tly-pay.status.\${state}\`) }}
                    </span>
                    <mt-button
                        v-if="status && !status.connected"
                        variant="primary"
                        :disabled="!canConnect"
                        @click="connect"
                    >{{ $t('tly-pay.connection.connect') }}</mt-button>
                    <a
                        v-else-if="consoleOrigin"
                        class="sw-button tly-pay-hero__account"
                        :href="consoleOrigin"
                        target="_blank"
                        rel="noopener noreferrer"
                    >{{ $t('tly-pay.general.openAccount') }}</a>
                </div>
            </header>
            {% endblock %}

            {% block tly_pay_index_channel %}
            <div class="tly-pay-channel">
                <sw-single-select
                    v-if="salesChannelOptions.length > 0"
                    :label="$t('tly-pay.general.salesChannel')"
                    :options="salesChannelOptions"
                    :value="salesChannelId"
                    @update:value="onSalesChannel"
                />
                <mt-banner v-else variant="info">{{ $t('tly-pay.general.noSalesChannel') }}</mt-banner>
            </div>
            {% endblock %}

            {% block tly_pay_index_feedback %}
            <div role="status" aria-live="polite">
                <mt-banner v-if="result" class="tly-pay-feedback" :variant="resultVariant" :closable="!popupDone" @close="showResult(null)">
                    {{ resultText }}
                    <template v-if="popupDone"><br>{{ $t('tly-pay.general.popupClose') }}</template>
                    <div v-if="retryState" class="tly-pay-feedback__actions">
                        <mt-button variant="secondary" size="small" :disabled="busy" @click="retry">
                            {{ $t('tly-pay.connection.retry') }}
                        </mt-button>
                    </div>
                </mt-banner>
                <mt-banner v-else-if="status && status.unverified" class="tly-pay-feedback" variant="info">
                    {{ $t('tly-pay.connection.unverified') }}
                </mt-banner>
                <mt-banner v-else-if="status && status.last_err && tab === 'settings'" class="tly-pay-feedback" variant="critical">
                    {{ $t(resultKeyFor(status.last_err)) }}
                </mt-banner>
            </div>
            {% endblock %}

            {% block tly_pay_index_tabs %}
            <sw-tabs v-if="salesChannelId" class="tly-pay-tabs" position-identifier="tly-pay-index" default-item="orders">
                <template #default="{ active }">
                    <sw-tabs-item name="orders" :active-tab="tab" @click="onTab('orders')">
                        {{ $t('tly-pay.general.tabOrders') }}
                    </sw-tabs-item>
                    <sw-tabs-item name="settings" :active-tab="tab" @click="onTab('settings')">
                        {{ $t('tly-pay.general.tabSettings') }}
                    </sw-tabs-item>
                </template>
            </sw-tabs>
            {% endblock %}

            <sw-loader v-if="loading" />

            {% block tly_pay_index_content %}
            <template v-if="salesChannelId && status">
                <tly-pay-order-detail
                    v-if="tab === 'orders' && detailId"
                    :transaction-id="detailId"
                    :console-origin="consoleOrigin"
                    @back="detailId = null"
                    @result="showResult"
                />
                <tly-pay-orders
                    v-else-if="tab === 'orders'"
                    :key="salesChannelId"
                    :sales-channel-id="salesChannelId"
                    :console-origin="consoleOrigin"
                    @open="detailId = $event"
                />
                <tly-pay-settings
                    v-else
                    v-model:domain-id="domainId"
                    :status="status"
                    :domain-options="domainOptions"
                    :busy="busy"
                    :popup-state="popupState"
                    :payment-method="paymentMethod"
                    @connect="connect"
                    @refresh="refresh"
                    @disconnect="disconnect"
                    @save-checkout="saveCheckout"
                    @sync-icons="syncIcons"
                    @save-site="saveSite"
                />
            </template>
            {% endblock %}
        </sw-card-view>
    </template>
</sw-page>
{% endblock %}
`;var te="tly-pay-connect",x="tly-pay-connect",g="tly-pay-connect-result",b="tly-pay-connect-result",ae="popup,width=520,height=720",l=/^[A-Za-z0-9_-]{43}$/,v=/^[0-9a-f]{32}$/,w=/^[a-z0-9_]{1,64}$/;function k(e){try{return e.open("",te,ae)||null}catch{return null}}function T(e,t,a){return t&&!t.closed?(t.location.href=a,t.focus(),"popup"):(e.location.assign(a),"page")}function $(e){let t=i=>typeof e[i]=="string"?e[i]:"",a=t("tly_channel");if(!v.test(a))return null;let n=t("tly_popup")==="1";if(w.test(t("tly_result"))){let i=t("tly_state");return{channel:a,popup:n,result:t("tly_result"),...l.test(i)?{state:i}:{}}}return l.test(t("tly_state"))?{channel:a,popup:n,state:t("tly_state"),code:t("tly_code")}:null}function S(e,t){let a={...t,type:b};try{new e.BroadcastChannel(x).postMessage(a)}catch{}try{e.localStorage.setItem(g,JSON.stringify({...a,at:Date.now()}))}catch{}try{e.close()}catch{}return!e.closed}function P(e,t){let a=s=>{s&&s.type===b&&v.test(s.channel||"")&&w.test(s.result||"")&&t({channel:s.channel,attempt:l.test(s.attempt||"")?s.attempt:"",result:s.result,retry:typeof s.retry=="string"&&l.test(s.retry)?s.retry:""})},n=null;"BroadcastChannel"in e&&(n=new e.BroadcastChannel(x),n.onmessage=s=>a(s.data));let i=s=>{if(!(s.key!==g||!s.newValue))try{a(JSON.parse(s.newValue))}catch{}};return e.addEventListener("storage",i),()=>{n&&n.close(),e.removeEventListener("storage",i)}}function o(e){switch(e){case"paid":return"ok";case"partially_paid":case"overpaid":case"review_required":return"pending";case"expired":case"cancelled":return"muted";case"creating":case"failed":return"warn";default:return"off"}}var C=["saved","disconnected","checkout_saved","checkout_icons_synced","site_saved","reconcile_applied"],L=["connection_cancelled"];function h(e,t){return t.includes(e)?`tly-pay.result.${e}`:"tly-pay.result.default"}function p(e,t){return e&&t?`${e}/payments/detail?resource=payments&ref=${encodeURIComponent(t)}`:""}var Y="TlyPay\\Payment\\TlyPaymentHandler";function I(e,t){return(e?.checkout_icon_options||[]).map(a=>({...a,src:t(`tlypay/${a.file}`)}))}function A(e,t,a){let n=e.filter(i=>i!==t);return a?[...n,t]:n}function O(e){return[{name:"accepted",options:e.filter(t=>t.accepted)},{name:"other",options:e.filter(t=>!t.accepted)}].filter(t=>t.options.length>0)}function r(e,t){return e.filter(a=>t.includes(a.mark))}function R(e,t){return r(e,t).filter(a=>!a.accepted).map(a=>a.label)}function N(e,t){let a=r(e,t);return(a.length>0?a:e.filter(n=>n.accepted)).map(n=>n.label)}function u(e,t){return e.length<2?e.join(""):`${e.slice(0,-1).join(", ")} ${t} ${e[e.length-1]}`}function z(e,t){let a=e.indexOf(t);return a<0?[e,""]:[e.slice(0,a),e.slice(a+t.length)]}function m(e){return{mode:e?.checkout_mode||"embedded",icons:[...e?.checkout_icons||[]],coinNames:e?.checkout_coin_names===!0}}function E(e,t,a){let n=e.icons.length===t.icons.length&&e.icons.every(i=>t.icons.includes(i));return e.mode!==t.mode||e.coinNames!==t.coinNames||a&&!n}function M(e,t){return t&&e?.hasRoute?.("sw.settings.payment.detail")?{name:"sw.settings.payment.detail",params:{id:t}}:e?.hasRoute?.("sw.settings.payment.overview")?{name:"sw.settings.payment.overview"}:null}var q={"tly-pay":{general:{title:"TLY Pay",description:"Accept crypto payments at checkout",heroTitle:"TLY Pay for Shopware",heroSubtitle:"Accept crypto payments at checkout. Orders update automatically when a payment is confirmed.",openAccount:"Open TLY Pay account",salesChannel:"Sales Channel",noSalesChannel:"Add a Storefront Sales Channel with a domain to connect TLY Pay.",tabOrders:"Orders",tabSettings:"Settings",popupClose:"You can close this window."},status:{off:"Not connected",ok:"Connected",pending:"Wallet setup needed",warn:"Needs attention"},connection:{heading:{off:"Connect your TLY Pay account",ok:"Your store is connected",pending:"Finish the wallet setup in TLY Pay",warn:"TLY Pay is unavailable at checkout"},text:{off:"Authorize this Sales Channel in TLY Pay. The plugin securely receives and saves the configuration for you.",ok:"Payment credentials are valid. Complete a payment and check that its order updates to verify notification delivery.",warn:"Customers cannot choose Crypto payment until this is resolved. Follow the message above, then reload this page. If the problem continues, reconnect TLY Pay."},walletText:"Your store is connected. Finish the wallet setup in TLY Pay to start accepting payments; Crypto payment stays hidden at checkout until then.",walletRecheck:"This page checks again each time it opens; the plugin also rechecks automatically, so no reconnect is needed once the wallet is ready.",step1:"A TLY Pay window opens. Sign in to your account; if your browser blocks the window, the same steps continue in this tab.",step2:"Check the store website and payment permissions, then approve the connection.",step3:"This page updates automatically. The plugin validates your store and configures payment notifications.",requirements:"The Storefront domain needs public HTTPS and the same currency as your TLY Pay payment configuration.",paymentMethodHint:"Customers see Crypto payment once it is assigned to this Sales Channel (Sales Channels > Payment and shipping) and the connection is ready.",domain:"Storefront domain",connect:"Connect TLY Pay",reconnect:"Reconnect TLY Pay",popupOpen:"Finish the connection in the TLY Pay window.",refresh:"Refresh status",unverified:"TLY Pay could not be verified just now; checkout stays available and the next check runs automatically.",retry:"Retry connection validation"},checkout:{title:"Checkout",text:"Choose where customers pay. The hosted page is also used when the payment window cannot open.",legend:"Checkout mode",embedded:{label:"Embedded checkout",text:"The payment window opens on your checkout page; customers stay on your shop."},hosted:{label:"Hosted checkout page",text:"Customers are sent to the TLY Pay payment page and return to your shop after paying."}},appearance:{title:"Checkout appearance",text:"Choose the coin icons customers see next to Crypto payment at checkout.",empty:"Connect TLY Pay to choose checkout icons.",preview:"Preview",previewHint:"Default storefront look",iconsLegend:"Checkout icons",group:{accepted:"Accepted by your TLY Pay store",other:"Not enabled in your store yet"},usdtTitle:"USDT (also USDT0)",noteOne:"{coins} isn't enabled in your TLY Pay store yet. Customers will see the icon but can't pay with it.",noteMany:"{coins} aren't enabled in your TLY Pay store yet. Customers will see the icons but can't pay with them.",enable:"Enable in TLY Pay",none:"No icons selected. Checkout shows the title without coin icons.",customize:"Customize text",namesShown:"coin names shown",namesHidden:"coin names hidden",titleLabel:"Title",titleDefault:"Crypto payment",titleEdit:"Edit in Payment methods",titleHelp:"The title is the name of this payment method in Shopware. Change or translate it in Settings > Payment methods.",names:"Show coin names under the title",adds:'Adds "{sentence}"',payWith:"Pay with {coins}.",payWithDefault:"Pay with supported crypto assets through TLY Pay Checkout.",and:"and",save:"Save changes",unsaved:"Unsaved changes",sync:"Sync with TLY Pay store",syncing:"Syncing...",syncTitle:"Select exactly the coins your TLY Pay store accepts now"},advanced:{title:"Advanced",note:"Do not change this unless you maintain the site.",legend:"Site",standard:{label:"Standard",text:"The default TLY Pay site."},test:{label:"Test",text:"The shared test site."},save:"Save"},disconnect:{title:"Disconnect TLY Pay",text:"Removes the saved credentials and the account binding from this Sales Channel so you can connect a different TLY Pay account. Existing orders are kept, but payments of the previous connection stop updating until the same account is connected again.",confirm:"I understand that new payments stop until this Sales Channel is connected again.",button:"Disconnect"},orders:{emptyTitle:"No TLY Pay orders yet",emptyText:"Orders appear here as soon as a customer chooses Crypto payment at checkout, with the status and amount of the linked Payment.",readFailed:"The TLY Pay order records could not be read. Reload this page to try again.",noMatch:"No orders match this filter.",filter:{all:"All",open:"Open",paid:"Paid",attention:"Needs attention",closed:"Closed",creating:"Creating"},column:{order:"Order",status:"Status",amount:"Amount",checkout:"Checkout",payment:"Payment ID",updated:"Updated",actions:"Actions"},details:"Details",embedded:"Embedded",hosted:"Hosted"},detail:{back:"All TLY Pay orders",notFound:"No TLY Pay payment is linked to this order.",orderTitle:"Order #{number}",transactionState:"Payment state in Shopware",orderRef:"Order reference sent to TLY Pay",checkoutOrigin:"Checkout origin",openOrder:"Open order",paymentTitle:"TLY Pay payment",creationRejected:"TLY Pay rejected the payment request ({code}). The customer can pay the order again from the order page.",creating:"The payment is being created. The plugin retries automatically until TLY Pay confirms it.",localStatus:"Status in this shop",version:"version {version}",clientRef:"Client ref",settlement:"Settlement",openInTly:"Open in TLY Pay",transfersHint:"Transfers and payouts are shown in TLY Pay.",liveTitle:"Live status from TLY Pay",activated:"Activated",expires:"Expires",stale:"TLY Pay reports a status this shop has not applied yet. Reconcile to apply it now.",reconcile:"Reconcile",unavailable:"Could not reach TLY Pay. The status above is the last one this shop applied; reload to try again.",historyTitle:"Status history",historyEmpty:"No notifications received yet."},paymentStatus:{open:"Open",paid:"Paid",partially_paid:"Partially paid",overpaid:"Overpaid",review_required:"Review required",expired:"Expired",cancelled:"Cancelled",creating:"Creating",failed:"Creation failed"},dashboard:{title:"Start accepting crypto payments with TLY Pay.",text:"Connect your TLY Pay account to finish setting up this shop. Your payment credentials and Webhook are configured automatically after you authorize the connection.",attention:"TLY Pay is currently unavailable at checkout. Open TLY Pay to see why.",open:"Open TLY Pay"},result:{platform_store_inactive:"Activate your store in TLY Pay, then reconnect.",platform_currency_mismatch:"Use the same fiat currency in this Sales Channel domain and your TLY Pay store, then reconnect.",platform_webhook_mismatch:"In TLY Pay, open Integrations > Webhooks and enable the payment notification endpoint for this shop. Then reconnect TLY Pay.",store_unavailable:"Reconnect the store that created this payment to resume updates.",connection_unavailable:"Connection is unavailable. Install the current TLY Pay plugin release.",connection_expired:"This connection request expired. Click Connect TLY Pay to start again.",connection_cancelled:"The connection was cancelled. Your existing configuration was kept.",connection_invalid:"The saved TLY Pay connection cannot be read. Disconnect TLY Pay and connect again.",saved:"TLY Pay was connected and validated.",disconnected:"TLY Pay was disconnected. Connect an account to accept payments again.",disconnect_unconfirmed:"Confirm that you understand the consequences before disconnecting.",checkout_saved:"Checkout settings saved.",checkout_icons_synced:"Checkout icons now match the coins your TLY Pay store accepts.",checkout_mode_invalid:"Choose a valid checkout mode.",reconcile_applied:"The latest TLY Pay status was applied to this order.",reconcile_unavailable:"This order has no TLY Pay payment to reconcile yet.",reconcile_failed:"Reconciliation failed. Try again in a few minutes.",api_key_required:"Authorize the connection again to obtain valid payment credentials.",invalid_api_key:"The payment credential is invalid. Authorize the connection again.",unauthorized:"Payment credentials were rejected. Reconnect TLY Pay to authorize this Sales Channel again.",forbidden:"Payment permissions are missing. Reconnect TLY Pay and approve the requested permissions.",store_inactive:"Your store is inactive in TLY Pay. Activate it in your account, then reload this page.",fiat_required:"Use the same fiat currency in this Sales Channel domain and your TLY Pay store, then reconnect.",currency_mismatch:"Use the same fiat currency in this Sales Channel domain and your TLY Pay store, then reconnect.",store_identity_mismatch:"This authorization belongs to a different TLY Pay store than the one connected to this Sales Channel. Disconnect TLY Pay before connecting a different store. The previous configuration was kept.",sales_channel_invalid:"Choose a Storefront Sales Channel domain with a currency, then try again.",invalid_webhook_endpoint_id:"TLY Pay returned an invalid response. The previous configuration was kept.",webhook_endpoint_mismatch:"The payment notification endpoint for this shop was not found in TLY Pay. Reconnect TLY Pay to restore it.",webhook_secret_invalid:"Payment notification credentials have changed. Reconnect TLY Pay to synchronize them.",duplicate_webhook_secret:"TLY Pay returned an invalid response. The previous configuration was kept.",webhook_endpoint_inactive:"Payment notifications are paused. Refresh the connection status. If notifications stay paused, reconnect TLY Pay.",invalid_webhook_binding:"TLY Pay returned an invalid response. The previous configuration was kept.",webhook_url_changed:"The Storefront domain of this Sales Channel changed after it was connected. Reconnect TLY Pay with the current domain.",https_required:"TLY Pay must reach your shop over public HTTPS to send payment notifications, so local or IP addresses such as http://127.0.0.1 cannot be connected. Give the Sales Channel a public https:// domain, then connect again.",invalid_webhook_secret:"TLY Pay returned an invalid response. The previous configuration was kept.",invalid_store_context:"TLY Pay returned an invalid response. The previous configuration was kept.",invalid_webhook_response:"TLY Pay returned an invalid response. The previous configuration was kept.",unavailable:"TLY Pay is temporarily unavailable. Your credentials are saved. Reload this page to check again.",upstream_unavailable:"Your Shopware server could not reach TLY Pay. Check that the hosting firewall allows outbound HTTPS and that the server certificates are current, then try again. The previous configuration was kept.",invalid_response:"TLY Pay returned an invalid response. The previous configuration was kept.",persistence_failed:"Shopware could not save the configuration. Try again; the previous configuration was kept.",default:"TLY Pay could not validate the connection. Reload this page to check again. If the problem continues, reconnect TLY Pay.",site_saved:"Site saved. Reconnect.",site_invalid:"Choose Standard or Test."}}};var{Criteria:c}=Shopware.Data,ie="8a243080f92e4c719546314b577cf82b",D=e=>/^https:\/\//i.test(e?.url||""),j=Object.keys(q["tly-pay"].result),F={template:f,inject:["tlyPayApiService","repositoryFactory"],data(){return{salesChannels:[],salesChannelId:null,domainId:null,status:null,paymentMethod:null,loading:!0,busy:!1,tab:"orders",result:null,retryState:"",popupState:null,popupAttempt:"",popupDone:!1,detailId:null,unlisten:null}},computed:{salesChannel(){return this.salesChannels.find(e=>e.id===this.salesChannelId)||null},salesChannelOptions(){return this.salesChannels.map(e=>({value:e.id,label:e.translated?.name||e.name}))},domainOptions(){return Array.from(this.salesChannel?.domains||[]).filter(e=>D(e)).map(e=>({value:e.id,label:`${e.url} (${e.currency?.isoCode||""})`}))},state(){return this.status?.state||"off"},consoleOrigin(){return this.status?.console_origin||""},canConnect(){return!!this.status?.release_complete&&!!this.domainId&&!this.busy},markSrc(){return Shopware.Filter.getByName("asset")("tlypay/tly-pay-mark.svg")},resultVariant(){return C.includes(this.result)?"positive":L.includes(this.result)?"info":"critical"},resultText(){return this.result?this.$t(h(this.result,j)):""}},created(){this.unlisten=P(window,e=>this.onRelay(e)),this.init()},beforeUnmount(){this.unlisten&&this.unlisten()},methods:{async init(){let e=new c(1,100);e.addAssociation("domains.currency"),e.addSorting(c.sort("name","ASC"));let t=await this.repositoryFactory.create("sales_channel").search(e);this.salesChannels=Array.from(t).filter(n=>Array.from(n.domains||[]).some(i=>D(i))),this.loadPaymentMethod();let a=$(this.$route.query);if(a&&await this.handleReturn(a),!this.salesChannel){let n=this.salesChannels.find(i=>i.typeId===ie);this.salesChannelId=(n||this.salesChannels[0])?.id||null}await this.refresh()},async loadPaymentMethod(){try{let e=new c(1,1);e.addFilter(c.equals("handlerIdentifier",Y));let t=Array.from(await this.repositoryFactory.create("payment_method").search(e))[0];this.paymentMethod=t?{id:t.id,name:t.translated?.name||t.name||""}:null}catch{this.paymentMethod=null}},async handleReturn(e){this.salesChannelId=e.channel,this.tab="settings";let t={result:e.result,retry:!1};e.result||(t=await this.tlyPayApiService.complete(e.channel,e.state,e.code).catch(()=>({result:"unavailable",retry:!1})));let a=t.retry?e.state:"";this.$router.replace({name:"tly.pay.index"}),e.popup&&(this.popupDone=S(window,{channel:e.channel,attempt:e.state,result:t.result,retry:a})),this.showResult(t.result,a)},onRelay(e){!this.popupAttempt||this.popupAttempt!==e.attempt||this.salesChannelId!==e.channel||(this.popupAttempt="",this.popupState=null,this.tab="settings",this.showResult(e.result,e.retry),this.refresh())},async refresh(){if(!this.salesChannelId){this.loading=!1;return}this.loading=!0;try{this.status=await this.tlyPayApiService.status(this.salesChannelId)}catch{this.status=null,this.showResult("unavailable")}finally{this.loading=!1}let e=this.domainOptions.map(t=>t.value);this.status?.domain_id&&e.includes(this.status.domain_id)?this.domainId=this.status.domain_id:e.includes(this.domainId)||(this.domainId=e[0]||null)},onSalesChannel(e){this.popupAttempt="",this.popupState=null,this.salesChannelId=e,this.detailId=null,this.result=null,this.retryState="",this.refresh()},onTab(e){this.tab=e,this.detailId=null,e==="settings"&&this.refresh()},connect(){let e=k(window);this.popupAttempt="",this.popupState=e?"open":null,this.busy=!0,this.tlyPayApiService.start(this.salesChannelId,this.domainId,e!==null).then(t=>{if(!t.redirect_url)throw t;e&&(this.popupAttempt=new URL(t.redirect_url).searchParams.get("state")),T(window,e,t.redirect_url)}).catch(t=>{e&&e.close(),this.popupState=null,this.showResult(t?.result||"unavailable")}).finally(()=>{this.busy=!1})},async retry(){this.busy=!0;let e=await this.tlyPayApiService.retry(this.salesChannelId,this.retryState).catch(()=>({result:"unavailable",retry:!0}));this.busy=!1,this.showResult(e.result,e.retry?this.retryState:""),this.refresh()},async disconnect(e){this.busy=!0;let t=await this.tlyPayApiService.disconnect(this.salesChannelId,e).catch(()=>({result:"persistence_failed"}));this.busy=!1,this.showResult(t.result),this.refresh()},async saveCheckout({mode:e,icons:t,coinNames:a}){this.busy=!0;let n=await this.tlyPayApiService.saveCheckout(this.salesChannelId,e,t,a).catch(()=>({result:"checkout_mode_invalid"}));this.busy=!1,this.showResult(n.result),this.refresh()},async syncIcons(){this.busy=!0;let e=await this.tlyPayApiService.syncIcons(this.salesChannelId).catch(()=>({result:"unavailable"}));this.busy=!1,this.showResult(e.result),this.refresh()},async saveSite(e){this.busy=!0;let t=await this.tlyPayApiService.saveSite(e).catch(()=>({result:"site_invalid"}));this.busy=!1,this.showResult(t.result),this.refresh()},resultKeyFor(e){return h(e,j)},showResult(e,t=""){this.result=e||null,this.retryState=t||""}}};var U=`{% block tly_pay_orders %}
<div class="tly-pay-orders-view">
    <sw-loader v-if="loading && !list" />
    <mt-banner v-else-if="failed" variant="critical">{{ $t('tly-pay.orders.readFailed') }}</mt-banner>
    <!-- The empty state only explains: until the Sales Channel is connected the page header holds the one Connect TLY Pay. -->
    <section v-else-if="empty" class="tly-pay-panel tly-pay-empty">
        <h2 class="tly-pay-panel__title">{{ $t('tly-pay.orders.emptyTitle') }}</h2>
        <p>{{ $t('tly-pay.orders.emptyText') }}</p>
    </section>
    <template v-else-if="list">
        <ul class="tly-pay-filters">
            <li v-for="key in filters" :key="key">
                <button type="button" :class="{ 'is-current': key === filter }" :aria-current="key === filter ? 'page' : null" @click="setFilter(key)">
                    {{ $t(\`tly-pay.orders.filter.\${key}\`) }} ({{ list.counts[key] }})
                </button>
            </li>
        </ul>
        <div class="tly-pay-orders-scroll">
        <table class="tly-pay-orders">
            <thead>
                <tr>
                    <th scope="col">{{ $t('tly-pay.orders.column.order') }}</th>
                    <th scope="col">{{ $t('tly-pay.orders.column.status') }}</th>
                    <th scope="col">{{ $t('tly-pay.orders.column.amount') }}</th>
                    <th scope="col">{{ $t('tly-pay.orders.column.checkout') }}</th>
                    <th scope="col">{{ $t('tly-pay.orders.column.payment') }}</th>
                    <th scope="col">{{ $t('tly-pay.orders.column.updated') }}</th>
                    <th scope="col"><span class="sw-sr-only">{{ $t('tly-pay.orders.column.actions') }}</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-if="list.rows.length === 0">
                    <td colspan="7">{{ $t('tly-pay.orders.noMatch') }}</td>
                </tr>
                <tr v-for="row in list.rows" :key="row.transaction_id">
                    <td>
                        <router-link :to="{ name: 'sw.order.detail', params: { id: row.order_id } }">
                            <strong>#{{ row.order_number }}</strong>
                        </router-link>
                    </td>
                    <td>
                        <span :class="['tly-pay-status', \`tly-pay-status--\${kind(row.status)}\`]">
                            <span class="tly-pay-status__dot" aria-hidden="true"></span>
                            {{ $t(\`tly-pay.paymentStatus.\${row.status}\`) }}
                        </span>
                    </td>
                    <td>{{ row.amount }} {{ row.currency }}</td>
                    <td>{{ $t(\`tly-pay.orders.\${row.checkout_mode}\`) }}</td>
                    <td>
                        <template v-if="!row.payment_id">&mdash;</template>
                        <a v-else-if="paymentLink(row.payment_id)" :href="paymentLink(row.payment_id)" target="_blank" rel="noopener noreferrer"><code>{{ row.payment_id }}</code></a>
                        <code v-else>{{ row.payment_id }}</code>
                    </td>
                    <td>{{ time(row.updated_at) }}</td>
                    <td class="tly-pay-orders__actions">
                        <mt-button size="small" variant="secondary" @click="$emit('open', row.transaction_id)">
                            {{ $t('tly-pay.orders.details') }}
                        </mt-button>
                    </td>
                </tr>
            </tbody>
        </table>
        </div>
        <sw-pagination
            v-if="list.total > list.limit"
            :page="list.page"
            :limit="list.limit"
            :total="list.total"
            :steps="[list.limit]"
            :total-visible="7"
            @page-change="paginate"
        />
    </template>
</div>
{% endblock %}
`;var le=["all","open","paid","attention","closed","creating"],H={template:U,inject:["tlyPayApiService"],props:{salesChannelId:{type:String,required:!0},consoleOrigin:{type:String,default:""}},emits:["open"],data(){return{filters:le,filter:"all",page:1,list:null,failed:!1,loading:!0}},computed:{empty(){return this.list!==null&&this.list.counts.all===0}},created(){this.load()},methods:{async load(){this.loading=!0;try{this.list=await this.tlyPayApiService.orders(this.salesChannelId,this.filter,this.page),this.page=this.list.page,this.failed=!1}catch{this.failed=!0}finally{this.loading=!1}},setFilter(e){this.filter=e,this.page=1,this.load()},paginate({page:e}){this.page=e,this.load()},kind(e){return o(e)},paymentLink(e){return p(this.consoleOrigin,e)},time(e){return e?Shopware.Filter.getByName("date")(`${e.replace(" ","T")}Z`):""}}};var B=`{% block tly_pay_order_detail %}
<div class="tly-pay-order-detail">
    <p class="tly-pay-back">
        <mt-button variant="secondary" size="small" @click="$emit('back')">&larr; {{ $t('tly-pay.detail.back') }}</mt-button>
    </p>
    <sw-loader v-if="loading && !detail" />
    <mt-banner v-else-if="missing" variant="attention">{{ $t('tly-pay.detail.notFound') }}</mt-banner>
    <div v-else-if="detail" class="tly-pay-detail">
        <section class="tly-pay-panel">
            <h2 class="tly-pay-panel__title">{{ $t('tly-pay.detail.orderTitle', { number: detail.order_number }) }}</h2>
            <dl class="tly-pay-facts">
                <template v-if="detail.transaction_state">
                    <dt>{{ $t('tly-pay.detail.transactionState') }}</dt>
                    <dd>{{ detail.transaction_state }}</dd>
                </template>
                <template v-if="detail.order_ref !== detail.order_number">
                    <dt>{{ $t('tly-pay.detail.orderRef') }}</dt>
                    <dd><code>{{ detail.order_ref }}</code></dd>
                </template>
                <dt>{{ $t('tly-pay.orders.column.checkout') }}</dt>
                <dd>{{ $t(\`tly-pay.orders.\${detail.checkout_mode}\`) }}</dd>
                <dt>{{ $t('tly-pay.detail.checkoutOrigin') }}</dt>
                <dd><code>{{ detail.checkout_origin }}</code></dd>
            </dl>
            <router-link :to="{ name: 'sw.order.detail', params: { id: detail.order_id } }">
                {{ $t('tly-pay.detail.openOrder') }}
            </router-link>
        </section>

        <section class="tly-pay-panel">
            <h2 class="tly-pay-panel__title">{{ $t('tly-pay.detail.paymentTitle') }}</h2>
            <template v-if="!detail.payment_id">
                <span :class="['tly-pay-status', \`tly-pay-status--\${kind(detail.status)}\`]">
                    <span class="tly-pay-status__dot" aria-hidden="true"></span>{{ $t(\`tly-pay.paymentStatus.\${detail.status}\`) }}
                </span>
                <p v-if="detail.status === 'failed'">{{ $t('tly-pay.detail.creationRejected', { code: detail.creation_err }) }}</p>
                <p v-else>{{ $t('tly-pay.detail.creating') }}</p>
            </template>
            <template v-else>
                <dl class="tly-pay-facts">
                    <dt>{{ $t('tly-pay.orders.column.payment') }}</dt>
                    <dd><code>{{ detail.payment_id }}</code></dd>
                    <dt>{{ $t('tly-pay.detail.localStatus') }}</dt>
                    <dd>
                        <span :class="['tly-pay-status', \`tly-pay-status--\${kind(detail.status)}\`]">
                            <span class="tly-pay-status__dot" aria-hidden="true"></span>{{ $t(\`tly-pay.paymentStatus.\${detail.status}\`) }}
                        </span>
                        <span class="tly-pay-facts__meta">{{ $t('tly-pay.detail.version', { version: detail.status_version }) }}</span>
                    </dd>
                    <dt>{{ $t('tly-pay.orders.column.amount') }}</dt>
                    <dd>{{ detail.amount }} {{ detail.currency }}</dd>
                    <template v-if="detail.client_ref">
                        <dt>{{ $t('tly-pay.detail.clientRef') }}</dt>
                        <dd><code>{{ detail.client_ref }}</code></dd>
                    </template>
                    <template v-if="detail.settlement_state && detail.settlement_state !== 'idle'">
                        <dt>{{ $t('tly-pay.detail.settlement') }}</dt>
                        <dd>{{ detail.settlement_state }}</dd>
                    </template>
                </dl>
                <p v-if="consoleLink">
                    <a class="sw-button sw-button--primary" :href="consoleLink" target="_blank" rel="noopener noreferrer">{{ $t('tly-pay.detail.openInTly') }}</a>
                    <span class="tly-pay-panel__hint">{{ $t('tly-pay.detail.transfersHint') }}</span>
                </p>
                <h3 class="tly-pay-panel__title">{{ $t('tly-pay.detail.liveTitle') }}</h3>
                <template v-if="detail.live">
                    <dl class="tly-pay-facts">
                        <dt>{{ $t('tly-pay.orders.column.status') }}</dt>
                        <dd>
                            <span :class="['tly-pay-status', \`tly-pay-status--\${kind(detail.live.status)}\`]">
                                <span class="tly-pay-status__dot" aria-hidden="true"></span>{{ $t(\`tly-pay.paymentStatus.\${detail.live.status}\`) }}
                            </span>
                            <span class="tly-pay-facts__meta">{{ $t('tly-pay.detail.version', { version: detail.live.status_version }) }}</span>
                        </dd>
                        <template v-if="detail.live.activated_at">
                            <dt>{{ $t('tly-pay.detail.activated') }}</dt>
                            <dd>{{ time(detail.live.activated_at) }}</dd>
                        </template>
                        <dt>{{ $t('tly-pay.detail.expires') }}</dt>
                        <dd>{{ time(detail.live.payment_expires_at) }}</dd>
                        <dt>{{ $t('tly-pay.orders.column.updated') }}</dt>
                        <dd>{{ time(detail.live.updated_at) }}</dd>
                    </dl>
                    <mt-banner v-if="detail.stale" variant="attention">
                        {{ $t('tly-pay.detail.stale') }}
                        <div class="tly-pay-feedback__actions">
                            <mt-button variant="secondary" size="small" :disabled="reconciling" @click="reconcile">
                                {{ $t('tly-pay.detail.reconcile') }}
                            </mt-button>
                        </div>
                    </mt-banner>
                </template>
                <p v-else class="tly-pay-panel__hint">{{ $t('tly-pay.detail.unavailable') }}</p>
            </template>
        </section>

        <section v-if="detail.payment_id" class="tly-pay-panel tly-pay-detail__wide">
            <h2 class="tly-pay-panel__title">{{ $t('tly-pay.detail.historyTitle') }}</h2>
            <p v-if="detail.history.length === 0">{{ $t('tly-pay.detail.historyEmpty') }}</p>
            <ol v-else class="tly-pay-timeline">
                <li v-for="event in detail.history" :key="event.event_id" class="tly-pay-timeline__item">
                    <span :class="['tly-pay-status', \`tly-pay-status--\${kind(event.status)}\`]">
                        <span class="tly-pay-status__dot" aria-hidden="true"></span>{{ $t(\`tly-pay.paymentStatus.\${event.status}\`) }}
                    </span>
                    <span class="tly-pay-facts__meta">{{ $t('tly-pay.detail.version', { version: event.version }) }}</span>
                    <span>{{ time(event.received_at) }}</span>
                    <span class="tly-pay-timeline__outcome">{{ event.outcome }}<template v-if="event.diag_code"> ({{ event.diag_code }})</template></span>
                </li>
            </ol>
        </section>
    </div>
</div>
{% endblock %}
`;var K={template:B,inject:["tlyPayApiService"],props:{transactionId:{type:String,required:!0},consoleOrigin:{type:String,default:""}},emits:["back","result"],data(){return{detail:null,missing:!1,loading:!0,reconciling:!1}},computed:{consoleLink(){return p(this.consoleOrigin,this.detail?.payment_id)}},created(){this.load()},methods:{async load(){this.loading=!0;try{this.detail=await this.tlyPayApiService.order(this.transactionId)}catch{this.missing=!0}finally{this.loading=!1}},async reconcile(){this.reconciling=!0;let e=await this.tlyPayApiService.reconcile(this.transactionId).catch(()=>({result:"reconcile_failed"}));this.reconciling=!1,this.$emit("result",e.result),this.load()},kind(e){return o(e)},time(e){return e?Shopware.Filter.getByName("date")(e.includes("T")?e:`${e.replace(" ","T")}Z`):""}}};var W=`{% block tly_pay_settings %}
<div class="tly-pay-panels">
    <section id="tly-pay-setup-guide" class="tly-pay-panel">
        <h2 class="tly-pay-panel__title">{{ $t(\`tly-pay.connection.heading.\${state}\`) }}</h2>
        <template v-if="state === 'pending'">
            <p>{{ status.display_name }} &mdash; {{ $t('tly-pay.connection.walletText') }}</p>
            <p>{{ $t('tly-pay.connection.walletRecheck') }}</p>
        </template>
        <p v-else-if="state === 'ok'">{{ status.display_name }} &mdash; {{ $t('tly-pay.connection.text.ok') }}</p>
        <p v-else>{{ $t(\`tly-pay.connection.text.\${state}\`) }}</p>
        <template v-if="state !== 'ok'">
            <ol>
                <li>{{ $t('tly-pay.connection.step1') }}</li>
                <li>{{ $t('tly-pay.connection.step2') }}</li>
                <li>{{ $t('tly-pay.connection.step3') }}</li>
            </ol>
            <p>{{ $t('tly-pay.connection.requirements') }}</p>
        </template>
        <p v-if="status.connected" class="tly-pay-panel__hint">{{ $t('tly-pay.connection.paymentMethodHint') }}</p>
        <sw-single-select
            v-if="!status.connected"
            :label="$t('tly-pay.connection.domain')"
            :options="domainOptions"
            :value="domainId"
            @update:value="$emit('update:domainId', $event)"
        />
        <div role="status" aria-live="polite">
            <mt-banner v-if="popupState === 'open'" variant="info">
                {{ $t('tly-pay.connection.popupOpen') }}
                <mt-button variant="secondary" size="small" @click="$emit('refresh')">{{ $t('tly-pay.connection.refresh') }}</mt-button>
            </mt-banner>
        </div>
        <mt-button :variant="state === 'ok' ? 'secondary' : 'primary'" :disabled="!canConnect" @click="$emit('connect')">
            {{ status.connected ? $t('tly-pay.connection.reconnect') : $t('tly-pay.connection.connect') }}
        </mt-button>
    </section>

    <section id="tly-pay-checkout" class="tly-pay-panel">
        <h2 class="tly-pay-panel__title">{{ $t('tly-pay.checkout.title') }}</h2>
        <p>{{ $t('tly-pay.checkout.text') }}</p>
        <fieldset class="tly-pay-choice">
            <legend class="sw-sr-only">{{ $t('tly-pay.checkout.legend') }}</legend>
            <label v-for="mode in modes" :key="mode" class="tly-pay-choice__option">
                <input v-model="checkoutMode" type="radio" class="tly-pay-choice__input" name="tly-pay-checkout-mode" :value="mode">
                <span class="tly-pay-choice__card">
                    <span class="tly-pay-choice__title">{{ $t(\`tly-pay.checkout.\${mode}.label\`) }}</span>
                    <span class="tly-pay-choice__text">{{ $t(\`tly-pay.checkout.\${mode}.text\`) }}</span>
                    <span class="tly-pay-choice__check" aria-hidden="true"></span>
                </span>
            </label>
        </fieldset>
        <div id="tly-pay-checkout-appearance" class="tly-pay-appearance">
            <h3 class="tly-pay-appearance__title">{{ $t('tly-pay.appearance.title') }}</h3>
            <p class="tly-pay-appearance__desc">{{ $t('tly-pay.appearance.text') }}</p>
            <div v-if="!hasAccepted" class="tly-pay-appearance__empty">
                <span class="tly-pay-appearance__empty-icons" aria-hidden="true">
                    <img v-for="option in iconOptions.slice(0, 5)" :key="option.mark" :src="option.src" alt="" width="24" height="24">
                </span>
                <span>{{ $t('tly-pay.appearance.empty') }}</span>
            </div>
            <div v-else class="tly-pay-appearance__body">
                <div class="tly-pay-appearance__stage">
                    <span class="tly-pay-appearance__stage-label">{{ $t('tly-pay.appearance.preview') }}</span>
                    <span class="tly-pay-appearance__stage-hint">{{ $t('tly-pay.appearance.previewHint') }}</span>
                    <div class="tly-pay-appearance__stage-inner">
                        <div id="tly-pay-checkout-preview" class="tly-pay-preview">
                            <span class="tly-pay-preview__radio" aria-hidden="true"></span>
                            <div class="tly-pay-preview__label">
                                <strong class="tly-pay-preview__title">{{ title }}</strong>
                                <span v-if="shownIcons.length > 0" class="tly-pay-preview__icons">
                                    <img v-for="icon in shownIcons" :key="icon.mark" :src="icon.src" :alt="icon.label" width="24" height="24">
                                </span>
                                <p v-if="coinNames" class="tly-pay-preview__names">{{ coinNamesText }}</p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="tly-pay-appearance__controls">
                    <fieldset class="tly-pay-appearance__picker">
                        <legend class="sw-sr-only">{{ $t('tly-pay.appearance.iconsLegend') }}</legend>
                        <div
                            v-for="group in iconGroups"
                            :key="group.name"
                            class="tly-pay-appearance__group"
                            role="group"
                            :aria-labelledby="\`tly-pay-appearance-group-\${group.name}\`"
                        >
                            <p :id="\`tly-pay-appearance-group-\${group.name}\`" class="tly-pay-appearance__group-title">
                                <span :class="['tly-pay-appearance__dot', { 'tly-pay-appearance__dot--off': group.name !== 'accepted' }]" aria-hidden="true"></span>
                                {{ $t(\`tly-pay.appearance.group.\${group.name}\`) }}
                            </p>
                            <div class="tly-pay-appearance__coins">
                                <label
                                    v-for="option in group.options"
                                    :key="option.mark"
                                    class="tly-pay-coin"
                                    :title="option.mark === 'usdt' ? $t('tly-pay.appearance.usdtTitle') : null"
                                >
                                    <input
                                        type="checkbox"
                                        class="tly-pay-coin__input"
                                        name="tly-pay-checkout-icons"
                                        :value="option.mark"
                                        :checked="checkoutIcons.includes(option.mark)"
                                        @change="onIcon(option.mark, $event.target.checked)"
                                    >
                                    <span class="tly-pay-coin__tile">
                                        <span class="tly-pay-coin__check" aria-hidden="true">
                                            <svg viewBox="0 0 12 12" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M2.6 6.3 5 8.6l4.5-5"/></svg>
                                        </span>
                                        <img class="tly-pay-coin__icon" :src="option.src" alt="" width="26" height="26">
                                        <span class="tly-pay-coin__name">{{ option.label }}</span>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </fieldset>
                    <div class="tly-pay-appearance__notes" aria-live="polite">
                        <p v-if="unaccepted.length > 0" id="tly-pay-appearance-warn" class="tly-pay-appearance__note tly-pay-appearance__note--warn">
                            <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 1.2 15 14H1L8 1.2Zm-.8 4.6v4h1.6v-4H7.2Zm0 5.4v1.6h1.6v-1.6H7.2Z"/></svg>
                            <span>
                                {{ warnParts[0] }}<b>{{ unacceptedText }}</b>{{ warnParts[1] }}
                                <a
                                    v-if="status.console_origin"
                                    class="tly-pay-appearance__enable"
                                    :href="status.console_origin"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >{{ $t('tly-pay.appearance.enable') }}</a>
                            </span>
                        </p>
                        <p v-else-if="shownIcons.length === 0" id="tly-pay-appearance-none" class="tly-pay-appearance__note tly-pay-appearance__note--quiet">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="8" cy="8" r="6.2"/><path d="M8 7.2v4M8 4.8v.6"/></svg>
                            <span>{{ $t('tly-pay.appearance.none') }}</span>
                        </p>
                    </div>
                    <details class="tly-pay-appearance__text">
                        <summary>
                            <svg class="tly-pay-appearance__chevron" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 3.5 4.5 4.5L6 12.5"/></svg>
                            <span class="tly-pay-appearance__text-label">{{ $t('tly-pay.appearance.customize') }}</span>
                            <span class="tly-pay-appearance__values">
                                <span>{{ title }}</span>
                                <span class="tly-pay-appearance__values-names">{{ coinNames ? $t('tly-pay.appearance.namesShown') : $t('tly-pay.appearance.namesHidden') }}</span>
                            </span>
                        </summary>
                        <div class="tly-pay-appearance__text-body">
                            <div class="tly-pay-appearance__field">
                                <span class="tly-pay-appearance__field-label">{{ $t('tly-pay.appearance.titleLabel') }}</span>
                                <div class="tly-pay-appearance__field-row">
                                    <span id="tly-pay-appearance-title" class="tly-pay-appearance__title-value">{{ title }}</span>
                                    <router-link v-if="titleRoute" class="tly-pay-appearance__edit" :to="titleRoute">
                                        {{ $t('tly-pay.appearance.titleEdit') }}
                                    </router-link>
                                </div>
                                <p class="tly-pay-appearance__meta">{{ $t('tly-pay.appearance.titleHelp') }}</p>
                            </div>
                            <label class="tly-pay-appearance__switch">
                                <input
                                    v-model="coinNames"
                                    type="checkbox"
                                    role="switch"
                                    class="tly-pay-appearance__switch-input"
                                    name="tly-pay-checkout-coin-names"
                                    aria-describedby="tly-pay-appearance-names-example"
                                >
                                <span class="tly-pay-appearance__switch-track" aria-hidden="true"></span>
                                <span>
                                    {{ $t('tly-pay.appearance.names') }}
                                    <small id="tly-pay-appearance-names-example">{{ $t('tly-pay.appearance.adds', { sentence: coinNamesText }) }}</small>
                                </span>
                            </label>
                        </div>
                    </details>
                </div>
            </div>
            <div class="tly-pay-appearance__actions">
                <span class="tly-pay-appearance__save">
                    <mt-button variant="primary" :disabled="busy || !dirty" @click="saveCheckout">
                        {{ $t('tly-pay.appearance.save') }}
                    </mt-button>
                    <span class="tly-pay-appearance__status" role="status">{{ dirty ? $t('tly-pay.appearance.unsaved') : '' }}</span>
                </span>
                <button
                    v-if="hasAccepted"
                    type="button"
                    :class="['tly-pay-appearance__sync', { 'is-busy': syncing }]"
                    :title="$t('tly-pay.appearance.syncTitle')"
                    :disabled="busy"
                    @click="syncIcons"
                >
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13.5 8a5.5 5.5 0 1 1-1.6-3.9"/><path d="M13.5 2.5v3h-3"/></svg>
                    <span>{{ syncing ? $t('tly-pay.appearance.syncing') : $t('tly-pay.appearance.sync') }}</span>
                </button>
            </div>
        </div>
    </section>

    <details id="tly-pay-advanced" class="tly-pay-panel tly-pay-advanced">
        <summary class="tly-pay-advanced__summary">
            <span class="tly-pay-panel__title">{{ $t('tly-pay.advanced.title') }}</span>
            <span class="tly-pay-advanced__chevron" aria-hidden="true"></span>
        </summary>
        <p class="tly-pay-advanced__note">{{ $t('tly-pay.advanced.note') }}</p>
        <div class="tly-pay-advanced__body">
            <fieldset class="tly-pay-choice tly-pay-choice--sites">
                <legend class="sw-sr-only">{{ $t('tly-pay.advanced.legend') }}</legend>
                <label v-for="site in sites" :key="site" class="tly-pay-choice__option">
                    <input v-model="siteMode" type="radio" class="tly-pay-choice__input" name="tly-pay-site-mode" :value="site">
                    <span class="tly-pay-choice__card">
                        <span class="tly-pay-choice__title">{{ $t(\`tly-pay.advanced.\${site}.label\`) }}</span>
                        <span class="tly-pay-choice__text">{{ $t(\`tly-pay.advanced.\${site}.text\`) }}</span>
                        <span class="tly-pay-choice__check" aria-hidden="true"></span>
                    </span>
                </label>
            </fieldset>
            <mt-button variant="secondary" :disabled="busy" @click="$emit('save-site', siteMode)">
                {{ $t('tly-pay.advanced.save') }}
            </mt-button>
        </div>
        <div v-if="status.connected" id="tly-pay-disconnect" class="tly-pay-advanced__disconnect">
            <h2 class="tly-pay-panel__title">{{ $t('tly-pay.disconnect.title') }}</h2>
            <p>{{ $t('tly-pay.disconnect.text') }}</p>
            <mt-checkbox :checked="confirmed" :label="$t('tly-pay.disconnect.confirm')" @update:checked="confirmed = $event" />
            <mt-button variant="critical" :disabled="busy || !confirmed" @click="$emit('disconnect', confirmed)">
                {{ $t('tly-pay.disconnect.button') }}
            </mt-button>
        </div>
    </details>
</div>
{% endblock %}
`;var G="%coins%",Z={template:W,props:{status:{type:Object,required:!0},domainId:{type:String,default:null},domainOptions:{type:Array,required:!0},busy:{type:Boolean,default:!1},popupState:{type:String,default:null},paymentMethod:{type:Object,default:null}},emits:["update:domainId","connect","refresh","disconnect","save-checkout","sync-icons","save-site"],data(){let e=m(this.status);return{checkoutMode:e.mode,checkoutIcons:e.icons,coinNames:e.coinNames,syncing:!1,siteMode:this.status.site_mode||"standard",confirmed:!1,modes:["embedded","hosted"],sites:["standard","test"]}},computed:{state(){return this.status.state||"off"},canConnect(){return this.status.release_complete&&!!this.domainId&&!this.busy},iconOptions(){return I(this.status,Shopware.Filter.getByName("asset"))},iconGroups(){return O(this.iconOptions)},hasAccepted(){return this.iconOptions.some(e=>e.accepted)},shownIcons(){return r(this.iconOptions,this.checkoutIcons)},unaccepted(){return R(this.iconOptions,this.checkoutIcons)},unacceptedText(){return u(this.unaccepted,this.$t("tly-pay.appearance.and"))},warnParts(){let e=this.unaccepted.length===1?"tly-pay.appearance.noteOne":"tly-pay.appearance.noteMany";return z(this.$t(e,{coins:G}),G)},title(){return this.paymentMethod?.name||this.$t("tly-pay.appearance.titleDefault")},titleRoute(){return M(this.$router,this.paymentMethod?.id)},coinNamesText(){let e=N(this.iconOptions,this.checkoutIcons);return e.length>0?this.$t("tly-pay.appearance.payWith",{coins:u(e,this.$t("tly-pay.appearance.and"))}):this.$t("tly-pay.appearance.payWithDefault")},dirty(){return E(m(this.status),{mode:this.checkoutMode,icons:this.checkoutIcons,coinNames:this.coinNames},this.hasAccepted)}},watch:{"status.checkout_mode"(e){this.checkoutMode=e||"embedded"},"status.checkout_icons"(e){this.checkoutIcons=[...e||[]]},"status.checkout_coin_names"(e){this.coinNames=e===!0},"status.site_mode"(e){this.siteMode=e||"standard"},busy(e){e||(this.syncing=!1)}},methods:{onIcon(e,t){this.checkoutIcons=A(this.checkoutIcons,e,t)},saveCheckout(){this.$emit("save-checkout",{mode:this.checkoutMode,icons:this.hasAccepted?this.shownIcons.map(e=>e.mark):null,coinNames:this.coinNames})},syncIcons(){this.syncing=!0,this.$emit("sync-icons")}}};var V=`{% block tly_pay_dashboard_banner %}
<section v-if="view === 'onboarding'" class="tly-pay-banner">
    <span class="tly-pay-banner__mark"><img :src="markSrc" alt="" width="52" height="25"></span>
    <div class="tly-pay-banner__body">
        <h2 class="tly-pay-banner__title">{{ $t('tly-pay.dashboard.title') }}</h2>
        <p class="tly-pay-banner__text">{{ $t('tly-pay.dashboard.text') }}</p>
        <router-link class="sw-button sw-button--primary" :to="{ name: 'tly.pay.index' }">
            {{ $t('tly-pay.connection.connect') }}
        </router-link>
    </div>
</section>
<mt-banner v-else-if="view === 'wallet'" class="tly-pay-banner-notice" variant="info">
    {{ $t('tly-pay.connection.walletText') }}
    <router-link :to="{ name: 'tly.pay.index' }">{{ $t('tly-pay.dashboard.open') }}</router-link>
</mt-banner>
<mt-banner v-else-if="view === 'attention'" class="tly-pay-banner-notice" variant="attention">
    {{ $t('tly-pay.dashboard.attention') }}
    <router-link :to="{ name: 'tly.pay.index' }">{{ $t('tly-pay.dashboard.open') }}</router-link>
</mt-banner>
{% endblock %}
`;var J={template:V,inject:["tlyPayApiService"],data(){return{states:null}},computed:{view(){if(this.states===null)return null;let e=Object.values(this.states);return e.length===0?"onboarding":e.includes("warn")?"attention":e.includes("pending")?"wallet":null},markSrc(){return Shopware.Filter.getByName("asset")("tlypay/tly-pay-mark.svg")}},created(){this.tlyPayApiService.overview().then(e=>{this.states=e.connections||{}}).catch(()=>{this.states=null})}};var X=`{% block sw_dashboard_index_content_intro_content %}
{% parent %}
<tly-pay-dashboard-banner />
{% endblock %}
`;Shopware.Component.register("tly-pay-index",F);Shopware.Component.register("tly-pay-orders",H);Shopware.Component.register("tly-pay-order-detail",K);Shopware.Component.register("tly-pay-settings",Z);Shopware.Component.register("tly-pay-dashboard-banner",J);Shopware.Component.override("sw-dashboard-index",{template:X});Shopware.Module.register("tly-pay",{type:"plugin",name:"tly-pay",title:"tly-pay.general.title",description:"tly-pay.general.description",color:"#5989fe",icon:"regular-credit-card",routes:{index:{component:"tly-pay-index",path:"index",meta:{parentPath:"sw.settings.index.plugins"}}},settingsItem:{group:"plugins",to:"tly.pay.index",icon:"regular-credit-card"}});})();
